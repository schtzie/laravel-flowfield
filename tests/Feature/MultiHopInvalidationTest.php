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

    public function test_max_invalidation_depth_stops_at_exact_hop_boundary_on_four_level_chain(): void
    {
        // Chain: A <- B <- C <- D; adding E under D triggers invalidation from D upward.
        $a = CyclicNode::create(['name' => 'A']);
        $b = CyclicNode::create(['name' => 'B', 'parent_id' => $a->id]);
        $c = CyclicNode::create(['name' => 'C', 'parent_id' => $b->id]);
        $d = CyclicNode::create(['name' => 'D', 'parent_id' => $c->id]);

        $key = fn (CyclicNode $n): string => "flowfield:testing:mh_orgs:{$n->id}:child_count";

        $prime = function () use ($a, $b, $c, $d): void {
            FlowFieldCache::resetMemoizedState();
            $a->fresh()->child_count;
            $b->fresh()->child_count;
            $c->fresh()->child_count;
            $d->fresh()->child_count;
        };

        // depth = 1: D (hop 0) and C (hop 1) invalidated; B and A stay cached.
        config(['flowfield.max_invalidation_depth' => 1]);
        $prime();
        CyclicNode::create(['name' => 'E1', 'parent_id' => $d->id]);

        $this->assertNull(Cache::store('array')->get($key($d)));
        $this->assertNull(Cache::store('array')->get($key($c)));
        $this->assertSame(1, Cache::store('array')->get($key($b)));
        $this->assertSame(1, Cache::store('array')->get($key($a)));

        // depth = 2: D (hop 0), C (hop 1), and B (hop 2) invalidated; A stays cached.
        config(['flowfield.max_invalidation_depth' => 2]);
        $prime();
        CyclicNode::create(['name' => 'E2', 'parent_id' => $d->id]);

        $this->assertNull(Cache::store('array')->get($key($d)));
        $this->assertNull(Cache::store('array')->get($key($c)));
        $this->assertNull(Cache::store('array')->get($key($b)));
        $this->assertSame(1, Cache::store('array')->get($key($a)));
    }

    public function test_max_invalidation_depth_is_enforced_inside_batch_defer(): void
    {
        $a = CyclicNode::create(['name' => 'A']);
        $b = CyclicNode::create(['name' => 'B', 'parent_id' => $a->id]);
        $c = CyclicNode::create(['name' => 'C', 'parent_id' => $b->id]);
        $d = CyclicNode::create(['name' => 'D', 'parent_id' => $c->id]);

        $key = fn (CyclicNode $n): string => "flowfield:testing:mh_orgs:{$n->id}:child_count";

        $prime = function () use ($a, $b, $c, $d): void {
            FlowFieldCache::resetMemoizedState();
            $a->fresh()->child_count;
            $b->fresh()->child_count;
            $c->fresh()->child_count;
            $d->fresh()->child_count;
        };

        // depth = 0 inside defer: only direct parent D is invalidated.
        config(['flowfield.max_invalidation_depth' => 0]);
        $prime();
        FlowFieldBatch::defer(fn () => CyclicNode::create(['name' => 'E0', 'parent_id' => $d->id]));

        $this->assertNull(Cache::store('array')->get($key($d)));
        $this->assertSame(1, Cache::store('array')->get($key($c)));
        $this->assertSame(1, Cache::store('array')->get($key($b)));
        $this->assertSame(1, Cache::store('array')->get($key($a)));

        // depth = 1 inside defer: D and C invalidated; B and A stay cached.
        config(['flowfield.max_invalidation_depth' => 1]);
        $prime();
        FlowFieldBatch::defer(fn () => CyclicNode::create(['name' => 'E1', 'parent_id' => $d->id]));

        $this->assertNull(Cache::store('array')->get($key($d)));
        $this->assertNull(Cache::store('array')->get($key($c)));
        $this->assertSame(1, Cache::store('array')->get($key($b)));
        $this->assertSame(1, Cache::store('array')->get($key($a)));
    }

    public function test_negative_max_invalidation_depth_clamps_to_zero(): void
    {
        config(['flowfield.max_invalidation_depth' => -1]);

        $org = MultiHopOrg::create(['name' => 'NegDepthOrg']);
        $order = MultiHopOrder::create(['org_id' => $org->id]);

        $this->assertEquals(0, (float) $order->total_amount);
        $this->assertEquals(0, (float) $org->total_revenue);

        MultiHopLine::create(['order_id' => $order->id, 'amount' => 50]);

        $this->assertEquals(50, (float) $order->fresh()->total_amount);
        $this->assertEquals(0, (float) $org->fresh()->total_revenue);
    }

    public function test_max_invalidation_depth_reaches_deepest_default_and_beyond(): void
    {
        // Chain: N0 <- N1 <- N2 <- N3 <- N4 <- N5 <- N6 (7 levels / 6 hops from N6 to N0).
        $nodes = [];
        $parentId = null;

        for ($i = 0; $i <= 6; $i++) {
            $node = CyclicNode::create(['name' => "N{$i}", 'parent_id' => $parentId]);
            $nodes[$i] = $node;
            $parentId = $node->id;
        }

        $key = fn (CyclicNode $n): string => "flowfield:testing:mh_orgs:{$n->id}:child_count";

        $prime = function () use ($nodes): void {
            FlowFieldCache::resetMemoizedState();
            foreach ($nodes as $node) {
                $node->fresh()->child_count;
            }
        };

        // Default max_invalidation_depth = 5: N6 (hop 0) through N1 (hop 5) invalidated; N0 (hop 6) stays cached.
        config(['flowfield.max_invalidation_depth' => 5]);
        $prime();
        CyclicNode::create(['name' => 'Leaf5', 'parent_id' => $nodes[6]->id]);

        for ($i = 1; $i <= 6; $i++) {
            $this->assertNull(Cache::store('array')->get($key($nodes[$i])), "N{$i} should be invalidated at depth=5");
        }
        $this->assertSame(1, Cache::store('array')->get($key($nodes[0])));

        // Same boundary inside FlowFieldBatch::defer().
        $prime();
        FlowFieldBatch::defer(fn () => CyclicNode::create(['name' => 'Leaf5Batch', 'parent_id' => $nodes[6]->id]));

        for ($i = 1; $i <= 6; $i++) {
            $this->assertNull(Cache::store('array')->get($key($nodes[$i])), "N{$i} should be invalidated in batch at depth=5");
        }
        $this->assertSame(1, Cache::store('array')->get($key($nodes[0])));

        // max_invalidation_depth = 6: reaches the deepest root N0 (hop 6).
        config(['flowfield.max_invalidation_depth' => 6]);
        $prime();
        CyclicNode::create(['name' => 'Leaf6', 'parent_id' => $nodes[6]->id]);

        for ($i = 0; $i <= 6; $i++) {
            $this->assertNull(Cache::store('array')->get($key($nodes[$i])), "N{$i} should be invalidated at depth=6");
        }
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
