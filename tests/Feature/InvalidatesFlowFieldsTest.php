<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\Fixtures\TestPost;
use Schtzie\FlowField\Tests\TestCase;

class InvalidatesFlowFieldsTest extends TestCase
{
    protected TestCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = TestCustomer::create(['name' => 'Acme Corp']);

        // Prime balance cache
        TestEntry::withoutEvents(function () {
            TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice']);
        });

        // Force cache the current balance
        $this->customer->calcFlowFields('balance');
    }

    public function test_creating_entry_invalidates_cache(): void
    {
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));

        TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'invoice']);

        $this->assertNull(Cache::store('array')->get($cacheKey));
    }

    public function test_updating_entry_invalidates_cache(): void
    {
        $entry = TestEntry::withoutEvents(function () {
            return TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'invoice']);
        });

        $this->customer->calcFlowFields('balance');
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));

        $entry->update(['amount' => 75]);

        $this->assertNull(Cache::store('array')->get($cacheKey));
    }

    public function test_deleting_entry_invalidates_cache(): void
    {
        $entry = TestEntry::withoutEvents(function () {
            return TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'invoice']);
        });

        $this->customer->calcFlowFields('balance');
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));

        $entry->forceDelete();

        $this->assertNull(Cache::store('array')->get($cacheKey));
    }

    public function test_updating_irrelevant_column_skips_invalidation(): void
    {
        $entry = TestEntry::withoutEvents(function () {
            return TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'invoice']);
        });

        $this->customer->calcFlowFields('balance');
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $cachedValue = Cache::store('array')->get($cacheKey);

        // Update the timestamps only (no relevant columns)
        $entry->updated_at = now()->addHour();
        $entry->save();

        // Cache should still be there since no relevant columns changed
        $this->assertEquals($cachedValue, Cache::store('array')->get($cacheKey));
    }

    public function test_changing_foreign_key_invalidates_both_parents(): void
    {
        $customer2 = TestCustomer::create(['name' => 'Other Corp']);

        $entry = TestEntry::withoutEvents(function () {
            return TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'invoice']);
        });

        // Prime both customers' caches
        $this->customer->calcFlowFields('balance');
        $customer2->calcFlowFields('balance');

        $cacheKey1 = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $cacheKey2 = "flowfield:testing:test_customers:{$customer2->id}:balance";

        $this->assertNotNull(Cache::store('array')->get($cacheKey1));
        $this->assertNotNull(Cache::store('array')->get($cacheKey2));

        // Move entry from customer 1 to customer 2
        $entry->update(['customer_id' => $customer2->id]);

        // Both parents should be invalidated
        $this->assertNull(Cache::store('array')->get($cacheKey1));
        $this->assertNull(Cache::store('array')->get($cacheKey2));
    }

    public function test_auto_warm_recalculates_after_invalidation(): void
    {
        config(['flowfield.auto_warm' => true]);

        TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 200, 'type' => 'invoice']);

        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        // With auto_warm, the cache should be re-populated
        $this->assertNotNull(Cache::store('array')->get($cacheKey));
    }

    public function test_restoring_soft_deleted_entry_invalidates_cache(): void
    {
        $entry = TestEntry::withoutEvents(function () {
            return TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'invoice']);
        });

        $entry->delete(); // Soft delete
        $this->customer->calcFlowFields('balance');

        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));

        $entry->restore();

        $this->assertNull(Cache::store('array')->get($cacheKey));
    }

    public function test_transaction_rollback_with_auto_warm_does_not_cache_phantom_value(): void
    {
        config(['flowfield.auto_warm' => true]);
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertEquals(100, (float) Cache::store('array')->get($cacheKey));

        try {
            DB::transaction(function () {
                TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 500, 'type' => 'invoice']);
                throw new RuntimeException('Rollback');
            });
        } catch (RuntimeException) {
            // Expected rollback
        }

        $this->assertEquals(100, (float) Cache::store('array')->get($cacheKey));
    }

    public function test_transaction_commit_with_auto_warm_caches_committed_value(): void
    {
        config(['flowfield.auto_warm' => true]);
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";

        DB::transaction(function () use ($cacheKey) {
            TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 500, 'type' => 'invoice']);
            // Not yet committed — cache should still hold old value
            $this->assertEquals(100, (float) Cache::store('array')->get($cacheKey));
        });

        $this->assertEquals(600, (float) Cache::store('array')->get($cacheKey));
    }

    public function test_count_on_specific_column_invalidates_when_column_changes(): void
    {
        $parent = new class extends Model
        {
            use HasFlowFields;

            protected $table = 'test_customers';

            protected $guarded = [];

            public function entries()
            {
                return $this->hasMany(TestEntry::class, 'customer_id');
            }

            #[FlowField(method: 'count', relation: 'entries', column: 'voided_at')]
            protected function voidedCount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $parentClass = $parent::class;
        $record = $parentClass::create(['name' => 'Col Count']);

        $childModel = new class extends Model
        {
            use InvalidatesFlowFields;

            protected $table = 'test_entries';

            protected $guarded = [];

            protected array $flowFieldTargets = [];

            public function setParentTarget(string $class): void
            {
                $this->flowFieldTargets = [$class => 'customer_id'];
            }
        };

        $entry = TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $record->id,
            'amount' => 10,
            'type' => 'invoice',
            'voided_at' => null,
        ]));

        $this->assertEquals(0, $record->voided_count);

        $child = $childModel::find($entry->id);
        $child->setParentTarget($parentClass);
        $child->update(['voided_at' => now()]);

        $this->assertEquals(1, $parentClass::find($record->id)->voided_count);
    }

    public function test_has_relevant_changes_with_table_qualified_column_and_empty_relevant_columns(): void
    {
        $qualifiedParent = new class extends Model
        {
            use HasFlowFields;

            protected $table = 'test_customers';

            protected $guarded = [];

            public function entries()
            {
                return $this->hasMany(TestEntry::class, 'customer_id');
            }

            #[FlowField(method: 'sum', relation: 'entries', column: 'test_entries.amount')]
            protected function qualifiedSum(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $parentClass = $qualifiedParent::class;
        $record = $parentClass::create(['name' => 'Qualified']);

        $childModel = new class extends Model
        {
            use InvalidatesFlowFields;

            protected $table = 'test_entries';

            protected $guarded = [];

            protected array $flowFieldTargets = [];

            public function setParentTarget(string $class): void
            {
                $this->flowFieldTargets = [$class => 'customer_id'];
            }
        };

        $entry = TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $record->id,
            'amount' => 10,
            'type' => 'invoice',
        ]));

        $this->assertEquals(10, (float) $record->qualified_sum);

        $child = $childModel::find($entry->id);
        $child->setParentTarget($parentClass);
        $child->update(['amount' => 35]);

        $this->assertEquals(35, (float) $parentClass::find($record->id)->qualified_sum);
    }

    public function test_explicit_morph_column_pair_syntax_invalidates_parent(): void
    {
        $post = TestPost::create(['title' => 'Explicit Pair']);

        $comment = new class extends Model
        {
            use InvalidatesFlowFields;

            protected $table = 'test_comments';

            protected $guarded = [];

            protected array $morphFlowFieldTargets = [
                ['type' => 'commentable_type', 'id' => 'commentable_id'],
            ];
        };

        $this->assertEquals(0, $post->comment_count);

        $comment::create([
            'commentable_type' => $post::class,
            'commentable_id' => $post->id,
            'body' => 'Hello',
        ]);

        $this->assertEquals(1, $post->fresh()->comment_count);
    }

    public function test_invalidates_flow_fields_ignores_non_flowfield_target_safely(): void
    {
        $child = new class extends Model
        {
            use InvalidatesFlowFields;

            protected $table = 'test_entries';

            protected $guarded = [];

            protected array $flowFieldTargets = [
                TestEntry::class => 'customer_id',
            ];
        };

        $record = $child::create([
            'customer_id' => $this->customer->id,
            'amount' => 5,
            'type' => 'invoice',
        ]);
        $record->update(['amount' => 15]);

        $this->assertEquals(15, (float) $record->fresh()->amount);
    }
}
