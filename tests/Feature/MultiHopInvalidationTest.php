<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Tests\TestCase;

class MultiHopInvalidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FlowFieldCache::resetMemoizedState();
        FlowFieldBatch::reset();

        Schema::create('mh_orgs', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('parent_id')->nullable();
            $table->timestamps();
        });

        Schema::create('mh_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('org_id')->constrained('mh_orgs');
            $table->timestamps();
        });

        Schema::create('mh_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('mh_orders');
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        FlowFieldBatch::reset();
        FlowFieldCache::resetMemoizedState();

        parent::tearDown();
    }

    public function test_three_level_chain_invalidates_parent_and_grandparent(): void
    {
        $org = MultiHopOrg::create(['name' => 'Acme']);
        $order = MultiHopOrder::create(['org_id' => $org->id]);

        $this->assertEquals(0, (float) $order->total_amount);
        $this->assertEquals(0, (float) $org->total_revenue);

        $line = MultiHopLine::create(['order_id' => $order->id, 'amount' => 120]);
        $this->assertEquals(120, (float) $order->fresh()->total_amount);
        $this->assertEquals(120, (float) $org->fresh()->total_revenue);

        $line->update(['amount' => 200]);
        $this->assertEquals(200, (float) $order->fresh()->total_amount);
        $this->assertEquals(200, (float) $org->fresh()->total_revenue);

        $line->delete();
        $this->assertEquals(0, (float) $order->fresh()->total_amount);
        $this->assertEquals(0, (float) $org->fresh()->total_revenue);
    }

    public function test_max_invalidation_depth_zero_stops_grandparent_propagation(): void
    {
        config(['flowfield.max_invalidation_depth' => 0]);

        $org = MultiHopOrg::create(['name' => 'DepthZero']);
        $order = MultiHopOrder::create(['org_id' => $org->id]);

        $this->assertEquals(0, (float) $order->total_amount);
        $this->assertEquals(0, (float) $org->total_revenue);

        MultiHopLine::create(['order_id' => $order->id, 'amount' => 75]);

        $this->assertEquals(75, (float) $order->fresh()->total_amount);
        $this->assertEquals(0, (float) $org->fresh()->total_revenue);
    }

    public function test_auto_warm_propagates_across_multiple_hops(): void
    {
        config(['flowfield.auto_warm' => true]);

        $org = MultiHopOrg::create(['name' => 'AutoWarmOrg']);
        $order = MultiHopOrder::create(['org_id' => $org->id]);

        MultiHopLine::create(['order_id' => $order->id, 'amount' => 300]);

        $orderKey = "flowfield:testing:mh_orders:{$order->id}:total_amount";
        $orgKey = "flowfield:testing:mh_orgs:{$org->id}:total_revenue";

        $this->assertEquals(300, (float) Cache::store('array')->get($orderKey));
        $this->assertEquals(300, (float) Cache::store('array')->get($orgKey));
    }

    public function test_cycle_guard_terminates_without_infinite_recursion(): void
    {
        $a = CyclicNode::create(['name' => 'A']);
        $b = CyclicNode::create(['name' => 'B', 'parent_id' => $a->id]);
        $a->update(['parent_id' => $b->id]);

        $this->assertEquals(1, $a->fresh()->child_count);
        $this->assertEquals(1, $b->fresh()->child_count);
    }

    public function test_rolled_back_transaction_skips_multi_hop_invalidation(): void
    {
        $org = MultiHopOrg::create(['name' => 'TxOrg']);
        $order = MultiHopOrder::create(['org_id' => $org->id]);

        MultiHopLine::create(['order_id' => $order->id, 'amount' => 100]);
        $this->assertEquals(100, (float) $org->fresh()->total_revenue);

        $orgKey = "flowfield:testing:mh_orgs:{$org->id}:total_revenue";

        try {
            DB::transaction(function () use ($order): void {
                MultiHopLine::create(['order_id' => $order->id, 'amount' => 500]);

                throw new RuntimeException('Rollback');
            });
        } catch (RuntimeException) {
            // Expected rollback
        }

        $this->assertEquals(100, (float) Cache::store('array')->get($orgKey));
    }

    public function test_multi_hop_propagation_works_inside_batch_defer(): void
    {
        $org = MultiHopOrg::create(['name' => 'BatchOrg']);
        $order = MultiHopOrder::create(['org_id' => $org->id]);

        $this->assertEquals(0, (float) $order->total_amount);
        $this->assertEquals(0, (float) $org->total_revenue);

        FlowFieldBatch::defer(function () use ($order): void {
            MultiHopLine::create(['order_id' => $order->id, 'amount' => 25]);
            MultiHopLine::create(['order_id' => $order->id, 'amount' => 75]);
        });

        $this->assertEquals(100, (float) $order->fresh()->total_amount);
        $this->assertEquals(100, (float) $org->fresh()->total_revenue);
    }
}

class MultiHopOrg extends Model
{
    use HasFlowFields;

    protected $table = 'mh_orgs';

    protected $guarded = [];

    public function lines()
    {
        return $this->hasManyThrough(MultiHopLine::class, MultiHopOrder::class, 'org_id', 'order_id');
    }

    #[FlowField(method: 'sum', relation: 'lines', column: 'amount')]
    protected function totalRevenue(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class MultiHopOrder extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    protected $table = 'mh_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        MultiHopOrg::class => 'org_id',
    ];

    public function lines()
    {
        return $this->hasMany(MultiHopLine::class, 'order_id');
    }

    #[FlowField(method: 'sum', relation: 'lines', column: 'amount')]
    protected function totalAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class MultiHopLine extends Model
{
    use InvalidatesFlowFields;

    protected $table = 'mh_lines';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        MultiHopOrder::class => 'order_id',
    ];
}

class CyclicNode extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    protected $table = 'mh_orgs';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        self::class => 'parent_id',
    ];

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    #[FlowField(method: 'count', relation: 'children')]
    protected function childCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}
