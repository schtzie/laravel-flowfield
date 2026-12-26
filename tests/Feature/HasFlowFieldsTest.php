<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use ReflectionMethod;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class HasFlowFieldsTest extends TestCase
{
    protected TestCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = TestCustomer::create(['name' => 'Acme Corp']);

        TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice']);
        TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 200, 'type' => 'invoice']);
        TestEntry::create(['customer_id' => $this->customer->id, 'amount' => -50, 'type' => 'credit']);
    }

    public function test_accessing_flow_field_calculates_on_cache_miss(): void
    {
        $balance = $this->customer->balance;

        $this->assertEquals(250, (float) $balance);
    }

    public function test_second_access_hits_cache(): void
    {
        // First access — triggers calculation
        $this->customer->balance;

        // Count queries on second access
        $queryCount = 0;
        DB::listen(function () use (&$queryCount) {
            $queryCount++;
        });

        $balance = $this->customer->balance;

        $this->assertEquals(250, (float) $balance);
        $this->assertEquals(0, $queryCount);
    }

    public function test_sum_with_where_conditions(): void
    {
        $this->assertEquals(300, (float) $this->customer->total_invoiced);
    }

    public function test_count_flow_field(): void
    {
        $this->assertEquals(3, $this->customer->entry_count);
    }

    public function test_exists_flow_field_true(): void
    {
        $this->assertTrue($this->customer->has_entries);
    }

    public function test_exists_flow_field_false(): void
    {
        $emptyCustomer = TestCustomer::create(['name' => 'Empty']);

        $this->assertFalse($emptyCustomer->has_entries);
    }

    public function test_avg_flow_field(): void
    {
        $this->assertEqualsWithDelta(83.33, (float) $this->customer->average_amount, 0.01);
    }

    public function test_min_flow_field(): void
    {
        $this->assertEquals(-50, (float) $this->customer->min_amount);
    }

    public function test_max_flow_field(): void
    {
        $this->assertEquals(200, (float) $this->customer->max_amount);
    }

    public function test_calc_flow_fields_forces_recalculation(): void
    {
        // Prime the cache with wrong value
        Cache::store('array')->put("flowfield:testing:test_customers:{$this->customer->id}:balance", 999);

        $this->customer->calcFlowFields('balance');

        $this->assertEquals(250, (float) $this->customer->balance);
    }

    public function test_flush_flow_fields_clears_cache(): void
    {
        // Prime cache
        $this->customer->balance;

        $this->customer->flushFlowFields('balance');

        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertNull(Cache::store('array')->get($cacheKey));
    }

    public function test_flush_all_flow_fields(): void
    {
        // Prime all caches
        $this->customer->balance;
        $this->customer->entry_count;

        $this->customer->flushFlowFields();

        $this->assertNull(Cache::store('array')->get("flowfield:testing:test_customers:{$this->customer->id}:balance"));
        $this->assertNull(Cache::store('array')->get("flowfield:testing:test_customers:{$this->customer->id}:entry_count"));
    }

    public function test_get_flow_field_definitions(): void
    {
        $definitions = $this->customer->getFlowFieldDefinitions();

        $this->assertArrayHasKey('balance', $definitions);
        $this->assertArrayHasKey('total_invoiced', $definitions);
        $this->assertArrayHasKey('entry_count', $definitions);
        $this->assertArrayHasKey('has_entries', $definitions);

        $this->assertEquals('sum', $definitions['balance']->method);
        $this->assertEquals('entries', $definitions['balance']->relation);
        $this->assertEquals('amount', $definitions['balance']->column);
    }

    public function test_with_flow_fields_scope(): void
    {
        TestCustomer::withFlowFields('balance', 'entry_count')->get();

        // After scope, values should be cached
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));
    }

    public function test_order_by_flow_field(): void
    {
        $customer2 = TestCustomer::create(['name' => 'Big Corp']);
        TestEntry::create(['customer_id' => $customer2->id, 'amount' => 1000, 'type' => 'invoice']);

        // Clear any cached static registry since we're creating new entries
        $customer2->flushFlowFields();

        $ordered = TestCustomer::orderByFlowField('balance', 'desc')->pluck('name')->toArray();

        $this->assertEquals('Big Corp', $ordered[0]);
        $this->assertEquals('Acme Corp', $ordered[1]);
    }

    public function test_flow_field_works_without_cache(): void
    {
        // Flush cache then access — should recalculate transparently
        Cache::store('array')->flush();

        $balance = $this->customer->balance;

        $this->assertEquals(250, (float) $balance);
    }

    public function test_order_by_flow_field_rejects_lookup_method(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TestCustomer::orderByFlowField('latest_entry_type')->get();
    }

    public function test_order_by_flow_field_rejects_invalid_column_identifier(): void
    {
        $model = new class extends TestCustomer
        {
            #[FlowField(method: 'sum', relation: 'entries', column: 'amount); DROP TABLE test_entries; --')]
            protected function unsafeSum(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $model::orderByFlowField('unsafe_sum')->get();
    }

    public function test_order_by_flow_field_rejects_non_has_one_or_many_relation(): void
    {
        $model = new class extends TestCustomer
        {
            public function selfBelongsTo()
            {
                return $this->belongsTo(TestCustomer::class, 'id');
            }

            #[FlowField(method: 'count', relation: 'selfBelongsTo')]
            protected function invalidRelationCount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $model::orderByFlowField('invalid_relation_count')->get();
    }

    public function test_order_by_flow_field_with_unknown_field_is_noop(): void
    {
        $results = TestCustomer::orderByFlowField('non_existent_field')->get();
        $this->assertCount(1, $results);
    }

    public function test_order_by_flow_field_supports_avg_min_max_exists_and_self_referencing(): void
    {
        $this->assertCount(1, TestCustomer::orderByFlowField('average_entry', 'desc')->get());
        $this->assertCount(1, TestCustomer::orderByFlowField('min_entry', 'asc')->get());
        $this->assertCount(1, TestCustomer::orderByFlowField('max_entry', 'desc')->get());
        $this->assertCount(1, TestCustomer::orderByFlowField('has_entries', 'desc')->get());

        $selfRef = new class extends TestCustomer
        {
            public function selfChildren()
            {
                return $this->hasMany(self::class, 'id', 'id');
            }

            #[FlowField(method: 'count', relation: 'selfChildren')]
            protected function selfCount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $this->assertCount(1, $selfRef::orderByFlowField('self_count', 'desc')->get());
    }

    public function test_order_by_flow_field_rejects_unsupported_method(): void
    {
        $model = new class extends TestCustomer
        {
            #[FlowField(method: 'median', relation: 'entries', column: 'amount')]
            protected function medianAmount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $model::orderByFlowField('median_amount')->get();
    }

    public function test_retrieved_fallback_registers_once_per_dispatcher_and_re_registers_on_new_dispatcher(): void
    {
        $method = new ReflectionMethod(TestCustomer::class, 'registerRetrievedFallback');
        $originalDispatcher = TestCustomer::getEventDispatcher();
        $eventName = 'eloquent.retrieved: '.TestCustomer::class;

        try {
            $dispatcherA = new Dispatcher($this->app);
            TestCustomer::setEventDispatcher($dispatcherA);
            $method->invoke($this->customer, TestCustomer::class, ['balance']);
            $method->invoke($this->customer, TestCustomer::class, ['entry_count']);
            $this->assertCount(1, $dispatcherA->getListeners($eventName));

            $dispatcherB = new Dispatcher($this->app);
            TestCustomer::setEventDispatcher($dispatcherB);
            $method->invoke($this->customer, TestCustomer::class, ['balance']);
            $this->assertCount(1, $dispatcherB->getListeners($eventName));

            $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
            Cache::store('array')->forget($cacheKey);
            TestCustomer::find($this->customer->id);
            $this->assertNotNull(Cache::store('array')->get($cacheKey));
        } finally {
            TestCustomer::setEventDispatcher($originalDispatcher);
        }
    }
}
