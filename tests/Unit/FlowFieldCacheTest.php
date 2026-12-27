<?php

namespace Schtzie\FlowField\Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldDefinition;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class FlowFieldCacheTest extends TestCase
{
    public function test_cache_key_format(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        $key = FlowFieldCache::buildKey($customer, 'balance');

        $this->assertEquals("flowfield:testing:test_customers:{$customer->id}:balance", $key);
    }

    public function test_put_and_get(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        FlowFieldCache::put($customer, 'balance', 100.50);

        $this->assertEquals(100.50, FlowFieldCache::get($customer, 'balance'));
    }

    public function test_get_returns_cached_value(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        FlowFieldCache::put($customer, 'balance', 42);

        $this->assertEquals(42, FlowFieldCache::get($customer, 'balance'));
    }

    public function test_get_returns_null_for_missing_values(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
    }

    public function test_invalidate_removes_specific_field(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        FlowFieldCache::put($customer, 'balance', 100);
        FlowFieldCache::put($customer, 'entry_count', 5);

        FlowFieldCache::invalidate(TestCustomer::class, $customer->id, 'balance');

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertEquals(5, FlowFieldCache::get($customer, 'entry_count'));
    }

    public function test_invalidate_all_removes_all_fields(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        FlowFieldCache::put($customer, 'balance', 100);
        FlowFieldCache::put($customer, 'entry_count', 5);

        FlowFieldCache::invalidateAll(TestCustomer::class, $customer->id);

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertNull(FlowFieldCache::get($customer, 'entry_count'));
    }

    public function test_cache_preserves_decimal_precision(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        FlowFieldCache::put($customer, 'balance', 1234.56789);

        $this->assertEquals(1234.56789, FlowFieldCache::get($customer, 'balance'));
    }

    public function test_cache_handles_boolean_values(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        FlowFieldCache::put($customer, 'has_entries', true);
        $this->assertTrue(FlowFieldCache::get($customer, 'has_entries'));

        FlowFieldCache::put($customer, 'has_entries', false);
        $this->assertFalse(FlowFieldCache::get($customer, 'has_entries'));
    }

    public function test_tagged_single_field_invalidation_keeps_other_fields(): void
    {
        config(['flowfield.tag_based' => true]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'Tagged']);
        FlowFieldCache::put($customer, 'balance', 100);
        FlowFieldCache::put($customer, 'entry_count', 5);

        FlowFieldCache::invalidate(TestCustomer::class, $customer->id, 'balance');

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertEquals(5, FlowFieldCache::get($customer, 'entry_count'));
    }

    public function test_tagged_invalidate_all_only_clears_target_record(): void
    {
        config(['flowfield.tag_based' => true]);
        FlowFieldCache::resetMemoizedState();

        $c1 = TestCustomer::create(['name' => 'One']);
        $c2 = TestCustomer::create(['name' => 'Two']);

        FlowFieldCache::put($c1, 'balance', 100);
        FlowFieldCache::put($c2, 'balance', 200);

        FlowFieldCache::invalidateAll(TestCustomer::class, $c1->id);

        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertEquals(200, FlowFieldCache::get($c2, 'balance'));
    }

    public function test_tagged_flush_isolates_non_flowfield_keys(): void
    {
        config(['flowfield.tag_based' => true]);
        FlowFieldCache::resetMemoizedState();

        Cache::store('array')->put('app:session:abc', 'keep-me', 3600);

        $customer = TestCustomer::create(['name' => 'Tagged Flush']);
        FlowFieldCache::put($customer, 'balance', 100);

        FlowFieldCache::flush();

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertEquals('keep-me', Cache::store('array')->get('app:session:abc'));
    }

    public function test_untagged_flush_throws_logic_exception(): void
    {
        config(['flowfield.tag_based' => false]);
        FlowFieldCache::resetMemoizedState();

        $this->expectException(LogicException::class);
        FlowFieldCache::flush();
    }

    public function test_cache_key_isolates_connections_and_encodes_colons(): void
    {
        $keyConnA = FlowFieldCache::buildKeyFromParts(TestCustomer::class, 'a:b', 'sum:1', 'conn_a');
        $keyConnB = FlowFieldCache::buildKeyFromParts(TestCustomer::class, 'a:b', 'sum:1', 'conn_b');
        $keySplit = FlowFieldCache::buildKeyFromParts(TestCustomer::class, 'a', 'b:sum:1', 'conn_a');
        $keyPercent = FlowFieldCache::buildKeyFromParts(TestCustomer::class, 'a%3Ab', 'sum:1', 'conn_a');

        $this->assertNotEquals($keyConnA, $keyConnB);
        $this->assertNotEquals($keyConnA, $keySplit);
        $this->assertNotEquals($keyConnA, $keyPercent);
        $this->assertEquals('flowfield:conn_a:test_customers:a%3Ab:sum%3A1', $keyConnA);
    }

    public function test_null_primary_key_throws_invalid_argument_exception(): void
    {
        $unsaved = new TestCustomer(['name' => 'Unsaved']);

        $this->expectException(InvalidArgumentException::class);
        FlowFieldCache::buildKey($unsaved, 'balance');
    }

    public function test_uses_tags_cache_respects_config_changes(): void
    {
        config(['flowfield.tag_based' => false]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'Switch']);
        FlowFieldCache::put($customer, 'balance', 10);
        $this->assertEquals(10, Cache::store('array')->get("flowfield:testing:test_customers:{$customer->id}:balance"));

        config(['flowfield.tag_based' => true]);
        FlowFieldCache::put($customer, 'entry_count', 2);
        $this->assertNull(Cache::store('array')->get("flowfield:testing:test_customers:{$customer->id}:entry_count"));
        $this->assertEquals(2, FlowFieldCache::get($customer, 'entry_count'));
    }

    public function test_put_with_explicit_ttl_stores_value(): void
    {
        $customer = TestCustomer::create(['name' => 'Ttl']);
        FlowFieldCache::put($customer, 'balance', 123, 60);

        $this->assertEquals(123, FlowFieldCache::get($customer, 'balance'));
    }

    public function test_invalidate_with_null_field_clears_all_fields(): void
    {
        $customer = TestCustomer::create(['name' => 'NullField']);
        FlowFieldCache::put($customer, 'balance', 50);
        FlowFieldCache::put($customer, 'entry_count', 3);

        FlowFieldCache::invalidate(TestCustomer::class, $customer->id);

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertNull(FlowFieldCache::get($customer, 'entry_count'));
    }

    public function test_non_flowfield_class_early_returns_safely(): void
    {
        $plain = new class extends Model
        {
            protected $table = 'test_customers';
        };

        FlowFieldCache::invalidate(\stdClass::class, 1, 'balance');
        FlowFieldCache::invalidateAll(\stdClass::class, 1);
        FlowFieldCache::warm($plain);

        $this->assertTrue(true);
    }

    public function test_uses_tags_falls_back_to_false_when_store_throws(): void
    {
        config([
            'flowfield.tag_based' => true,
            'flowfield.cache.store' => 'missing_nonexistent_store',
        ]);
        FlowFieldCache::resetMemoizedState();

        $method = new \ReflectionMethod(FlowFieldCache::class, 'usesTags');
        $this->assertFalse($method->invoke(null));
    }

    public function test_l1_cache_serves_repeated_reads_and_evicts_on_invalidate(): void
    {
        config(['flowfield.l1_cache' => true]);
        $customer = TestCustomer::create(['name' => 'L1']);

        FlowFieldCache::put($customer, 'balance', 42);
        // Remove directly from underlying store to prove L1 serves the read.
        Cache::store('array')->forget(FlowFieldCache::buildKey($customer, 'balance'));

        $this->assertSame(42, FlowFieldCache::get($customer, 'balance'));

        FlowFieldCache::invalidate(TestCustomer::class, $customer->id, 'balance');
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
    }

    public function test_l1_cache_respects_disabled_flag_and_max_entries_bound(): void
    {
        $customer = TestCustomer::create(['name' => 'L1Bound']);

        config(['flowfield.l1_cache' => false]);
        FlowFieldCache::resetMemoizedState();
        FlowFieldCache::put($customer, 'balance', 10);
        Cache::store('array')->forget(FlowFieldCache::buildKey($customer, 'balance'));
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));

        config(['flowfield.l1_cache' => true, 'flowfield.l1_max_entries' => 2]);
        FlowFieldCache::resetMemoizedState();
        FlowFieldCache::put($customer, 'f1', 1);
        FlowFieldCache::put($customer, 'f2', 2);
        FlowFieldCache::put($customer, 'f3', 3);

        Cache::store('array')->flush();
        $this->assertNull(FlowFieldCache::get($customer, 'f1'));
        $this->assertSame(2, FlowFieldCache::get($customer, 'f2'));
        $this->assertSame(3, FlowFieldCache::get($customer, 'f3'));
    }

    public function test_l1_cache_is_cleared_by_invalidate_all_and_reset_memoized_state(): void
    {
        config(['flowfield.l1_cache' => true]);
        $customer = TestCustomer::create(['name' => 'L1Reset']);

        FlowFieldCache::put($customer, 'balance', 77);
        Cache::store('array')->flush();
        $this->assertSame(77, FlowFieldCache::get($customer, 'balance'));

        FlowFieldCache::invalidateAll(TestCustomer::class, $customer->id);
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));

        FlowFieldCache::put($customer, 'balance', 88);
        Cache::store('array')->flush();
        FlowFieldCache::resetMemoizedState();
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
    }

    public function test_warm_throws_for_unpersisted_model(): void
    {
        $unsaved = new TestCustomer(['name' => 'Unsaved']);

        $this->expectException(InvalidArgumentException::class);
        FlowFieldCache::warm($unsaved);
    }

    public function test_warm_single_model_skips_group_by_and_caches_value(): void
    {
        $customer = TestCustomer::create(['name' => 'WarmSingle']);
        DB::flushQueryLog();
        DB::enableQueryLog();

        FlowFieldCache::warm($customer, ['balance']);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString('group by', strtolower($queries[0]['query']));
        $this->assertEquals(0, FlowFieldCache::get($customer, 'balance'));
    }

    public function test_global_zero_ttl_bypasses_l1_l2_and_warm(): void
    {
        config(['flowfield.cache.ttl' => 0]);
        $customer = TestCustomer::create(['name' => 'GlobalNoCache']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id, 'amount' => 75, 'type' => 'invoice',
        ]));

        FlowFieldCache::put($customer, 'balance', 999);
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertNull(Cache::store('array')->get("flowfield:testing:test_customers:{$customer->id}:balance"));

        $definition = TestCustomer::getFlowFieldDefinitions()['balance'];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $first = FlowFieldCache::remember($customer, 'balance', $definition);
        $second = FlowFieldCache::remember($customer, 'balance', $definition);
        FlowFieldCache::warm($customer, ['balance']);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(75, $first);
        $this->assertEquals(75, $second);
        $this->assertCount(2, $queries);
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
    }

    public function test_positive_field_ttl_overrides_global_zero_ttl(): void
    {
        config(['flowfield.cache.ttl' => 0]);
        $customer = TestCustomer::create(['name' => 'OverrideZero']);
        $definition = new FlowFieldDefinition('override_bal', 'sum', 'entries', 'amount', [], 300, null);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $first = FlowFieldCache::remember($customer, 'override_bal', $definition);
        $second = FlowFieldCache::remember($customer, 'override_bal', $definition);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(0, $first);
        $this->assertEquals(0, $second);
        $this->assertCount(1, $queries);
        $this->assertEquals(0, FlowFieldCache::get($customer, 'override_bal'));
    }

    public function test_calc_flow_fields_skips_attribute_and_global_zero_ttl(): void
    {
        $customer = TestCustomer::create(['name' => 'SkipCalc']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $customer->calcFlowFields('live_balance');
        $attrQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $attrQueries);
        $this->assertNull(FlowFieldCache::get($customer, 'live_balance'));

        config(['flowfield.cache.ttl' => 0]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $customer->calcFlowFields('balance');
        $globalQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $globalQueries);
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
    }

    public function test_negative_ttl_in_put_and_invalid_config_ttl_throw(): void
    {
        $customer = TestCustomer::create(['name' => 'NegativeTtl']);

        try {
            FlowFieldCache::put($customer, 'balance', 10, -5);
            $this->fail('Expected InvalidArgumentException for negative put TTL.');
        } catch (InvalidArgumentException) {
            $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        }

        config(['flowfield.cache.ttl' => -10]);
        try {
            FlowFieldCache::put($customer, 'balance', 10);
            $this->fail('Expected InvalidArgumentException for negative config TTL.');
        } catch (InvalidArgumentException) {
            $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        }

        config(['flowfield.cache.ttl' => 'invalid']);
        $this->expectException(InvalidArgumentException::class);
        FlowFieldCache::resolveTtl(null);
    }
}
