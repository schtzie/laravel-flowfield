<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldDefinition;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class ConfigurationBehaviorTest extends TestCase
{
    private function registerSpyStore(string $name = 'ff_spy'): SpyConfigArrayStore
    {
        $store = new SpyConfigArrayStore;

        Cache::extend($name, fn ($app) => Cache::repository($store));
        config([
            "cache.stores.{$name}" => ['driver' => $name],
            'flowfield.cache.store' => $name,
        ]);
        FlowFieldCache::resetMemoizedState();

        return $store;
    }

    private function registerFailingStore(string $name = 'ff_failing'): void
    {
        Cache::extend($name, fn ($app) => Cache::repository(new FailingConfigArrayStore));
        config([
            "cache.stores.{$name}" => ['driver' => $name],
            'flowfield.cache.store' => $name,
        ]);
        FlowFieldCache::resetMemoizedState();
    }

    public function test_default_published_config_matches_expected_defaults(): void
    {
        $defaults = require dirname(__DIR__, 2).'/config/flowfield.php';

        $this->assertSame([
            'cache' => [
                'store' => env('FLOWFIELD_CACHE_STORE'),
                'prefix' => 'flowfield',
                'ttl' => null,
                'batch_size' => env('FLOWFIELD_CACHE_BATCH_SIZE', 100),
            ],
            'auto_warm' => false,
            'tag_based' => true,
            'fail_open' => env('FLOWFIELD_FAIL_OPEN', false),
            'max_invalidation_depth' => 5,
            'l1_cache' => env('FLOWFIELD_L1_CACHE', true),
            'l1_max_entries' => 500,
            'order_by_strategy' => env('FLOWFIELD_ORDER_BY_STRATEGY', 'subquery'),
            'model_paths' => [],
        ], $defaults);
    }

    public function test_cache_store_null_uses_default_and_named_store_isolates_entries(): void
    {
        $customer = TestCustomer::create(['name' => 'StoreTest']);

        config([
            'cache.default' => 'array',
            'cache.stores.ff_isolated' => ['driver' => 'array'],
            'flowfield.cache.store' => null,
            'flowfield.tag_based' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        FlowFieldCache::put($customer, 'balance', 100);
        $defaultKey = FlowFieldCache::buildKey($customer, 'balance');
        $this->assertSame(100, Cache::store('array')->get($defaultKey));
        $this->assertNull(Cache::store('ff_isolated')->get($defaultKey));

        config(['flowfield.cache.store' => 'ff_isolated']);
        FlowFieldCache::resetMemoizedState();

        FlowFieldCache::put($customer, 'balance', 250);
        $isolatedKey = FlowFieldCache::buildKey($customer, 'balance');
        $this->assertSame(250, Cache::store('ff_isolated')->get($isolatedKey));
        $this->assertSame(100, Cache::store('array')->get($defaultKey));
    }

    public function test_cache_prefix_scopes_keys_and_tags(): void
    {
        config([
            'flowfield.cache.prefix' => 'erp_ff',
            'flowfield.tag_based' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'PrefixTest']);
        FlowFieldCache::put($customer, 'balance', 321);

        $this->assertMatchesRegularExpression(
            "/^erp_ff:e[0-9a-f]{16}:testing:test_customers:{$customer->id}:e[0-9a-f]{16}:balance$/",
            FlowFieldCache::buildKey($customer, 'balance'),
        );
        $this->assertSame("erp_ff:testing:test_customers:{$customer->id}", FlowFieldCache::buildTag(TestCustomer::class, $customer->id, 'testing'));
        $this->assertSame(321, FlowFieldCache::get($customer, 'balance'));
        $this->assertNull(Cache::store('array')->get('flowfield:__epoch__:root'));
    }

    public function test_cache_ttl_null_stores_forever_and_positive_ttl_expires_l2_only(): void
    {
        $spy = $this->registerSpyStore('ff_spy_ttl');
        $customer = TestCustomer::create(['name' => 'TtlTest']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id, 'amount' => 50, 'type' => 'invoice',
        ]));

        config(['flowfield.cache.ttl' => null]);
        $customer->calcFlowFields('balance');
        // root epoch + entity epoch + balance value are all persisted via forever().
        $this->assertSame(3, $spy->foreverCalls);
        $this->assertSame(0, $spy->putCalls);

        FlowFieldCache::flushL1();
        config(['flowfield.cache.ttl' => 120]);
        $customer->calcFlowFields('balance');
        $this->assertSame(1, $spy->putCalls);
        $this->assertSame(120, $spy->lastTtl);

        // Advancing time past L2 TTL does not expire L1 until L1 is cleared.
        $this->travel(121)->seconds();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fromL1 = $customer->balance;
        $l1Queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(50, $fromL1);
        $this->assertCount(0, $l1Queries);

        FlowFieldCache::flushL1();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $afterExpiry = $customer->balance;
        $recomputeQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(50, $afterExpiry);
        $this->assertCount(1, $recomputeQueries);
    }

    public function test_cache_ttl_zero_disables_caching_while_positive_field_override_caches(): void
    {
        $spy = $this->registerSpyStore('ff_spy_zero_ttl');
        config(['flowfield.cache.ttl' => 0]);

        $customer = TestCustomer::create(['name' => 'ZeroTtlConfig']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id, 'amount' => 80, 'type' => 'invoice',
        ]));

        $customer->calcFlowFields('balance');
        FlowFieldCache::warm($customer, ['balance']);
        $first = $customer->balance;
        $second = $customer->balance;

        $this->assertEquals(80, $first);
        $this->assertEquals(80, $second);
        $this->assertSame(0, $spy->putCalls);
        $this->assertSame(0, $spy->foreverCalls);
        $this->assertSame(0, $spy->getCalls);

        $override = new FlowFieldDefinition('override_sum', 'sum', 'entries', 'amount', [], 300, null);
        FlowFieldCache::remember($customer, 'override_sum', $override);
        FlowFieldCache::remember($customer, 'override_sum', $override);

        $this->assertSame(1, $spy->putCalls);
        $this->assertSame(300, $spy->lastTtl);
    }

    public function test_cache_ttl_negative_and_non_integer_values_throw(): void
    {
        config(['flowfield.cache.ttl' => -5]);
        try {
            FlowFieldCache::resolveTtl(null);
            $this->fail('Expected InvalidArgumentException for negative config TTL.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        config(['flowfield.cache.ttl' => 'not-an-int']);
        $this->expectException(InvalidArgumentException::class);
        FlowFieldCache::resolveTtl(null);
    }

    public function test_auto_warm_false_invalidates_only_and_true_selectively_rewarms_on_commit(): void
    {
        $customer = TestCustomer::create(['name' => 'AutoWarmTest']);
        $entry = TestEntry::create(['customer_id' => $customer->id, 'amount' => 100, 'type' => 'invoice']);

        // Default auto_warm = false: write invalidates cache; next read executes SQL.
        config(['flowfield.auto_warm' => false]);
        $this->assertEquals(100, $customer->balance);
        TestEntry::create(['customer_id' => $customer->id, 'amount' => 50, 'type' => 'invoice']);
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));

        // auto_warm = true: non-pointer update re-warms affected field only.
        config(['flowfield.auto_warm' => true]);
        $this->assertEquals(150, $customer->balance);
        $this->assertEquals(2, $customer->entry_count);

        $entry->update(['amount' => 125]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $balance = $customer->balance;
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(175, $balance);
        $this->assertCount(0, $queries);
    }

    public function test_tag_based_flag_does_not_block_epoch_flush(): void
    {
        $customer = TestCustomer::create(['name' => 'TagConfig']);

        config(['flowfield.tag_based' => true]);
        FlowFieldCache::resetMemoizedState();
        Cache::store('array')->put('app:keep', 'alive', 3600);
        FlowFieldCache::put($customer, 'balance', 40);
        FlowFieldCache::flush();

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertSame('alive', Cache::store('array')->get('app:keep'));

        config(['flowfield.tag_based' => false]);
        FlowFieldCache::resetMemoizedState();
        FlowFieldCache::put($customer, 'balance', 55);
        FlowFieldCache::invalidate(TestCustomer::class, $customer->id, 'balance');
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));

        FlowFieldCache::put($customer, 'balance', 66);
        FlowFieldCache::flush();
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertSame('alive', Cache::store('array')->get('app:keep'));
    }

    public function test_fail_open_false_propagates_and_true_falls_back_to_sql_and_swallows_flush_error(): void
    {
        $this->registerFailingStore('ff_failing_cfg');
        $customer = TestCustomer::create(['name' => 'FailOpenCfg']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id, 'amount' => 95, 'type' => 'invoice',
        ]));

        config(['flowfield.fail_open' => false]);
        try {
            $customer->balance;
            $this->fail('Expected RuntimeException when fail_open is false.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        config([
            'flowfield.fail_open' => true,
            'flowfield.tag_based' => false,
        ]);
        FlowFieldCache::resetMemoizedState();
        Log::shouldReceive('warning')->twice();

        $this->assertEquals(95, $customer->balance);

        FlowFieldCache::flush();
    }

    private function setUpCfgTables(): void
    {
        if (Schema::hasTable('cfg_orgs')) {
            return;
        }

        Schema::create('cfg_orgs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('cfg_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('cfg_orgs');
            $table->timestamps();
        });
        Schema::create('cfg_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('cfg_orders');
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    public function test_max_invalidation_depth_controls_propagation_and_clamps_negative_to_zero(): void
    {
        $this->setUpCfgTables();

        $org = CfgOrg::create(['name' => 'Acme']);
        $order = CfgOrder::create(['org_id' => $org->id]);
        CfgLine::withoutEvents(fn () => CfgLine::create(['order_id' => $order->id, 'amount' => 10]));

        // Depth 0 invalidates direct parent (CfgOrder) only.
        config(['flowfield.max_invalidation_depth' => 0]);
        $this->assertEquals(10, $order->total);
        $this->assertEquals(1, $org->order_count);
        CfgLine::create(['order_id' => $order->id, 'amount' => 20]);
        $this->assertNull(FlowFieldCache::get($order, 'total'));
        $this->assertEquals(1, FlowFieldCache::get($org, 'order_count'));

        // Negative depth clamps safely to 0.
        config(['flowfield.max_invalidation_depth' => -3]);
        $this->assertEquals(30, $order->total);
        CfgLine::create(['order_id' => $order->id, 'amount' => 30]);
        $this->assertNull(FlowFieldCache::get($order, 'total'));
        $this->assertEquals(1, FlowFieldCache::get($org, 'order_count'));

        // Depth 1 propagates through CfgOrder to CfgOrg.
        config(['flowfield.max_invalidation_depth' => 1]);
        $this->assertEquals(60, $order->total);
        CfgLine::create(['order_id' => $order->id, 'amount' => 40]);
        $this->assertNull(FlowFieldCache::get($order, 'total'));
        $this->assertNull(FlowFieldCache::get($org, 'order_count'));
    }

    public function test_l1_cache_true_skips_l2_and_false_always_reads_l2(): void
    {
        $spy = $this->registerSpyStore('ff_spy_l1');
        $customer = TestCustomer::create(['name' => 'L1Config']);

        config(['flowfield.l1_cache' => true]);
        $this->assertEquals(0, $customer->balance);
        $this->assertEquals(0, $customer->balance);
        $this->assertEquals(0, $customer->balance);
        // Cold read checks root + entity epoch once (ArrayStore::many calls get() per key); subsequent reads hit L1.
        $this->assertSame(2, $spy->getCalls);

        FlowFieldCache::flushL1();
        $spy->resetCounters();

        config(['flowfield.l1_cache' => false]);
        $this->assertEquals(0, $customer->balance);
        $this->assertEquals(0, $customer->balance);
        $this->assertEquals(0, $customer->balance);
        // Each read checks root epoch + entity epoch + value in L2 when L1 is off (ArrayStore::many counts 2 gets + 1 item get).
        $this->assertSame(9, $spy->getCalls);
    }

    public function test_l1_max_entries_evicts_oldest_fifo_and_clamps_zero_to_one(): void
    {
        $spy = $this->registerSpyStore('ff_spy_l1_max');
        $c1 = TestCustomer::create(['name' => 'One']);
        $c2 = TestCustomer::create(['name' => 'Two']);
        $c3 = TestCustomer::create(['name' => 'Three']);

        config([
            'flowfield.l1_cache' => true,
            'flowfield.l1_max_entries' => 2,
        ]);

        FlowFieldCache::put($c1, 'balance', 1);
        FlowFieldCache::put($c2, 'balance', 2);
        FlowFieldCache::put($c3, 'balance', 3); // evicts c1

        $spy->resetCounters();
        $this->assertSame(2, FlowFieldCache::get($c2, 'balance'));
        $this->assertSame(3, FlowFieldCache::get($c3, 'balance'));
        $this->assertSame(0, $spy->getCalls);

        $this->assertSame(1, FlowFieldCache::get($c1, 'balance'));
        // Evicted c1 fetches its entity epoch + item value from L2 (root epoch stays warm).
        $this->assertSame(2, $spy->getCalls);

        // Zero clamps to 1 entry: putting c2 evicts c1.
        FlowFieldCache::flushL1();
        config(['flowfield.l1_max_entries' => 0]);
        FlowFieldCache::put($c1, 'balance', 10);
        FlowFieldCache::put($c2, 'balance', 20);

        $spy->resetCounters();
        $this->assertSame(20, FlowFieldCache::get($c2, 'balance'));
        $this->assertSame(0, $spy->getCalls);

        $this->assertSame(10, FlowFieldCache::get($c1, 'balance'));
        $this->assertSame(2, $spy->getCalls);
    }

    public function test_order_by_strategy_config_supports_subquery_join_fallback_and_validation(): void
    {
        config(['flowfield.order_by_strategy' => 'subquery']);
        $subquerySql = strtolower(TestCustomer::orderByFlowField('balance', 'desc')->toSql());
        $this->assertStringNotContainsString('left join', $subquerySql);

        config(['flowfield.order_by_strategy' => 'join']);
        $joinSql = strtolower(TestCustomer::orderByFlowField('balance', 'desc')->toSql());
        $this->assertStringContainsString('left join', $joinSql);

        // Global 'join' falls back silently to 'subquery' on lookup / ofMany fields.
        $fallbackSql = strtolower(TestCustomer::orderByFlowField('latest_entry_type_inline', 'desc')->toSql());
        $this->assertStringNotContainsString('left join', $fallbackSql);

        config(['flowfield.order_by_strategy' => 'invalid']);
        try {
            TestCustomer::orderByFlowField('balance', 'desc');
            $this->fail('Expected InvalidArgumentException for invalid order_by_strategy string.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        config(['flowfield.order_by_strategy' => 123]);
        $this->expectException(InvalidArgumentException::class);
        TestCustomer::orderByFlowField('balance', 'desc');
    }

    public function test_combo_resilient_profile_fail_open_autowarm_tagged_and_finite_ttl(): void
    {
        $this->registerFailingStore('ff_failing_combo');
        config([
            'flowfield.tag_based' => true,
            'flowfield.fail_open' => true,
            'flowfield.cache.ttl' => 300,
            'flowfield.auto_warm' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'Resilient']);
        Log::shouldReceive('warning')->atLeast()->once();

        // Commit must succeed even when cache writes/invalidations fail during auto_warm.
        TestEntry::create(['customer_id' => $customer->id, 'amount' => 120, 'type' => 'invoice']);

        // Read falls back to live SQL without throwing.
        $this->assertEquals(120, $customer->balance);
    }

    public function test_combo_coroutine_safe_profile_l1_off_sees_external_l2_change_immediately(): void
    {
        $spy = $this->registerSpyStore('ff_spy_coro');
        config([
            'flowfield.l1_cache' => false,
            'flowfield.tag_based' => true,
            'flowfield.cache.ttl' => 60,
        ]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'Coroutine']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id, 'amount' => 40, 'type' => 'invoice',
        ]));

        Cache::store('ff_spy_coro')->tags(['flowfield:all'])->put('app:shared', 'keep', 60);
        $this->assertEquals(40, $customer->balance);

        // Simulate another coroutine updating L2 directly without touching local L1.
        FlowFieldCache::put($customer, 'balance', 99);
        $this->assertEquals(99, $customer->balance);

        // Tagged root flush removes FlowField keys while leaving unrelated entries intact.
        Cache::store('ff_spy_coro')->put('app:other', 'alive', 60);
        FlowFieldCache::flush();
        $this->assertSame('alive', Cache::store('ff_spy_coro')->get('app:other'));
        $this->assertGreaterThanOrEqual(2, $spy->getCalls);
    }

    public function test_combo_multihop_with_auto_warm_respects_depth_zero_and_depth_two(): void
    {
        $this->setUpCfgTables();
        $org = CfgOrg::create(['name' => 'MultiWarm']);
        $order = CfgOrder::create(['org_id' => $org->id]);
        CfgLine::withoutEvents(fn () => CfgLine::create(['order_id' => $order->id, 'amount' => 10]));

        config([
            'flowfield.auto_warm' => true,
            'flowfield.max_invalidation_depth' => 0,
        ]);
        $this->assertEquals(10, $order->total);
        $this->assertEquals(1, $org->order_count);

        CfgLine::create(['order_id' => $order->id, 'amount' => 15]);
        // Direct parent re-warmed immediately (0 SQL), grandparent untouched (still 1).
        DB::flushQueryLog();
        DB::enableQueryLog();
        $warmTotal = $order->total;
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(25, $warmTotal);
        $this->assertCount(0, $queries);
        $this->assertEquals(1, FlowFieldCache::get($org, 'order_count'));

        // Depth 2 propagates and auto-warms both CfgOrder and CfgOrg on commit.
        config(['flowfield.max_invalidation_depth' => 2]);
        $order2 = CfgOrder::create(['org_id' => $org->id]);
        CfgLine::create(['order_id' => $order2->id, 'amount' => 50]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $orgCount = $org->order_count;
        $order2Total = $order2->total;
        $warmQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(2, $orgCount);
        $this->assertEquals(50, $order2Total);
        $this->assertCount(0, $warmQueries);
    }

    public function test_combo_global_zero_ttl_skips_failing_store_on_reads_calc_and_warm_while_invalidate_still_runs(): void
    {
        $this->registerFailingStore('ff_failing_zero');
        config([
            'flowfield.cache.ttl' => 0,
            'flowfield.auto_warm' => true,
            'flowfield.l1_cache' => true,
            'flowfield.fail_open' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'NoCacheStrict']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id, 'amount' => 60, 'type' => 'invoice',
        ]));

        // Reads, calcFlowFields(), warm(), and put() bypass the store entirely.
        $customer->calcFlowFields('balance');
        FlowFieldCache::warm($customer, ['balance']);
        FlowFieldCache::put($customer, 'balance', 999);
        $this->assertEquals(60, $customer->balance);

        // Event-driven invalidateAll() still attempts L2 cleanup (in case prior keys or positive overrides exist).
        try {
            TestEntry::create(['customer_id' => $customer->id, 'amount' => 15, 'type' => 'invoice']);
            $this->fail('Expected RuntimeException from invalidateAll() when fail_open is false.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // An explicit positive field TTL still reaches the failing store and throws.
        $positiveDef = new FlowFieldDefinition('positive_bal', 'sum', 'entries', 'amount', [], 300, null);
        $this->expectException(RuntimeException::class);
        FlowFieldCache::remember($customer, 'positive_bal', $positiveDef);
    }

    public function test_combo_custom_prefix_and_store_isolate_tagged_flush_from_default_store(): void
    {
        config([
            'cache.stores.ff_alt' => ['driver' => 'array'],
            'flowfield.cache.store' => 'array',
            'flowfield.cache.prefix' => 'flowfield',
            'flowfield.tag_based' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'TenantIso']);
        FlowFieldCache::put($customer, 'balance', 111);

        config([
            'flowfield.cache.store' => 'ff_alt',
            'flowfield.cache.prefix' => 'tenant_ff',
        ]);
        FlowFieldCache::resetMemoizedState();

        Cache::store('ff_alt')->put('app:tenant_note', 'keep', 3600);
        FlowFieldCache::put($customer, 'balance', 222);

        FlowFieldCache::flush();

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertSame('keep', Cache::store('ff_alt')->get('app:tenant_note'));

        config([
            'flowfield.cache.store' => 'array',
            'flowfield.cache.prefix' => 'flowfield',
        ]);
        FlowFieldCache::resetMemoizedState();
        $this->assertSame(111, FlowFieldCache::get($customer, 'balance'));
    }

    public function test_combo_order_by_join_with_scope_override_fallback_and_fail_open_validation(): void
    {
        config([
            'flowfield.order_by_strategy' => 'join',
            'flowfield.fail_open' => true,
        ]);

        $joinSql = strtolower(TestCustomer::orderByFlowField('balance', 'desc')->toSql());
        $overrideSql = strtolower(TestCustomer::orderByFlowField('balance', 'desc', 'subquery')->toSql());
        $fallbackSql = strtolower(TestCustomer::orderByFlowField('latest_entry_type_inline', 'desc')->toSql());

        $this->assertStringContainsString('left join', $joinSql);
        $this->assertStringNotContainsString('left join', $overrideSql);
        $this->assertStringNotContainsString('left join', $fallbackSql);

        // fail_open never suppresses InvalidArgumentException on invalid strategy config.
        config(['flowfield.order_by_strategy' => 'typo']);
        $this->expectException(InvalidArgumentException::class);
        TestCustomer::orderByFlowField('balance', 'desc');
    }

    public function test_combo_batch_defer_with_auto_warm_and_depth_one_rewarms_once_on_exit(): void
    {
        $this->setUpCfgTables();
        $org = CfgOrg::create(['name' => 'BatchWarmOrg']);
        $order = CfgOrder::create(['org_id' => $org->id]);

        config([
            'flowfield.auto_warm' => true,
            'flowfield.max_invalidation_depth' => 1,
        ]);

        FlowFieldBatch::defer(function () use ($order): void {
            CfgLine::create(['order_id' => $order->id, 'amount' => 10]);
            CfgLine::create(['order_id' => $order->id, 'amount' => 20]);
            CfgLine::create(['order_id' => $order->id, 'amount' => 30]);
        });

        DB::flushQueryLog();
        DB::enableQueryLog();
        $orderTotal = $order->total;
        $orgCount = $org->order_count;
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(60, $orderTotal);
        $this->assertEquals(1, $orgCount);
        $this->assertCount(0, $queries);
    }

    private function setUpNestedTables(): void
    {
        if (Schema::hasTable('cfg_nest_orgs')) {
            return;
        }

        Schema::create('cfg_nest_orgs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('cfg_nest_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('cfg_nest_orgs');
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('cfg_nest_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('cfg_nest_customers');
            $table->timestamps();
        });
        Schema::create('cfg_nest_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('cfg_nest_orders');
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    /**
     * @return array{0: CfgNestOrg, 1: CfgNestOrg, 2: CfgNestCustomer, 3: CfgNestCustomer, 4: CfgNestCustomer, 5: CfgNestOrder, 6: CfgNestLine}
     */
    private function seedNestedHierarchy(): array
    {
        $this->setUpNestedTables();

        $org1 = CfgNestOrg::create(['name' => 'Org 1']);
        $org2 = CfgNestOrg::create(['name' => 'Org 2']);
        $c1 = CfgNestCustomer::create(['org_id' => $org1->id, 'name' => 'C1']);
        $c2 = CfgNestCustomer::create(['org_id' => $org1->id, 'name' => 'C2']);
        $c3 = CfgNestCustomer::create(['org_id' => $org2->id, 'name' => 'C3']);
        $o1 = CfgNestOrder::create(['customer_id' => $c1->id]);
        $o2 = CfgNestOrder::create(['customer_id' => $c2->id]);
        $o3 = CfgNestOrder::create(['customer_id' => $c3->id]);
        $l1 = CfgNestLine::withoutEvents(fn () => CfgNestLine::create(['order_id' => $o1->id, 'amount' => 100]));
        CfgNestLine::withoutEvents(fn () => CfgNestLine::create(['order_id' => $o2->id, 'amount' => 250]));
        CfgNestLine::withoutEvents(fn () => CfgNestLine::create(['order_id' => $o3->id, 'amount' => 50]));

        return [$org1, $org2, $c1, $c2, $c3, $o1, $l1];
    }

    public function test_nested_three_hop_eager_load_with_ttl_l1_and_eviction_configs(): void
    {
        $spy = $this->registerSpyStore('ff_spy_nested_3hop');
        $this->seedNestedHierarchy();
        $hasAfterQuery = method_exists(CfgNestCustomer::query(), 'afterQuery');

        // 1) cache.ttl = 300, l1_cache = true: cold runs 3 queries on L11+, warm runs 2 queries.
        config([
            'flowfield.cache.ttl' => 300,
            'flowfield.l1_cache' => true,
            'flowfield.l1_max_entries' => 500,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $coldOrgs = CfgNestOrg::with([
            'customers' => fn ($q) => $q->withFlowFields('total_revenue'),
        ])->get();
        $coldTotals = $coldOrgs->map(fn (CfgNestOrg $o) => (float) $o->customers->sum(fn (CfgNestCustomer $c) => (float) $c->total_revenue))->all();
        $coldQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([350.0, 50.0], $coldTotals);
        $this->assertCount($hasAfterQuery ? 3 : 5, $coldQueries);

        // Calling withFlowFields() again still runs warmBatch() (3 queries on L11+);
        // skipping withFlowFields() when L1/L2 is warm runs only 2 queries.
        $spy->resetCounters();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $reWarmOrgs = CfgNestOrg::with([
            'customers' => fn ($q) => $q->withFlowFields('total_revenue'),
        ])->get();
        $reWarmTotals = $reWarmOrgs->map(fn (CfgNestOrg $o) => (float) $o->customers->sum(fn (CfgNestCustomer $c) => (float) $c->total_revenue))->all();
        $reWarmQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([350.0, 50.0], $reWarmTotals);
        $this->assertCount($hasAfterQuery ? 3 : 5, $reWarmQueries);
        $this->assertSame(0, $spy->getCalls);

        // Clear pending Laravel 10 retrieved-fallback state before plain reads without withFlowFields().
        FlowFieldCache::clearPendingRetrievedFallbacks();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $warmOnlyOrgs = CfgNestOrg::with('customers')->get();
        $warmOnlyTotals = $warmOnlyOrgs->map(fn (CfgNestOrg $o) => (float) $o->customers->sum(fn (CfgNestCustomer $c) => (float) $c->total_revenue))->all();
        $warmOnlyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([350.0, 50.0], $warmOnlyTotals);
        $this->assertCount(2, $warmOnlyQueries);
        $this->assertSame(0, $spy->getCalls);

        // 2) l1_cache = false: reading warm L2 without withFlowFields() runs 2 SQL queries and hits L2 per customer.
        FlowFieldCache::flushL1();
        $spy->resetCounters();
        config(['flowfield.l1_cache' => false]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $l2Orgs = CfgNestOrg::with('customers')->get();
        $l2Totals = $l2Orgs->map(fn (CfgNestOrg $o) => (float) $o->customers->sum(fn (CfgNestCustomer $c) => (float) $c->total_revenue))->all();
        $l2Queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([350.0, 50.0], $l2Totals);
        $this->assertCount(2, $l2Queries);
        // 3 customers x (root epoch + entity epoch + item value) in ArrayStore.
        $this->assertSame(9, $spy->getCalls);

        // 3) l1_max_entries = 1: FIFO evicts earlier customers during warmBatch(), triggering L2 reads without extra SQL.
        FlowFieldCache::flushL1();
        $spy->resetCounters();
        config([
            'flowfield.l1_cache' => true,
            'flowfield.l1_max_entries' => 1,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $evictOrgs = CfgNestOrg::with([
            'customers' => fn ($q) => $q->withFlowFields('total_revenue'),
        ])->get();
        $evictTotals = $evictOrgs->map(fn (CfgNestOrg $o) => (float) $o->customers->sum(fn (CfgNestCustomer $c) => (float) $c->total_revenue))->all();
        $evictQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([350.0, 50.0], $evictTotals);
        $this->assertCount($hasAfterQuery ? 3 : 5, $evictQueries);
        $this->assertGreaterThanOrEqual(2, $spy->getCalls);

        // 4) cache.ttl = 0: withFlowFields() skips warming, reading each customer executes live SQL.
        FlowFieldCache::flushL1();
        $spy->resetCounters();
        config([
            'flowfield.cache.ttl' => 0,
            'flowfield.l1_max_entries' => 500,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $liveOrgs = CfgNestOrg::with([
            'customers' => fn ($q) => $q->withFlowFields('total_revenue'),
        ])->get();
        $liveTotals = $liveOrgs->map(fn (CfgNestOrg $o) => (float) $o->customers->sum(fn (CfgNestCustomer $c) => (float) $c->total_revenue))->all();
        $liveQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([350.0, 50.0], $liveTotals);
        $this->assertCount(5, $liveQueries);
        $this->assertSame(0, $spy->getCalls);
        $this->assertSame(0, $spy->putCalls);
    }

    public function test_nested_three_hop_eager_load_with_fail_open_true_falls_back_to_live_sql(): void
    {
        $this->seedNestedHierarchy();
        $this->registerFailingStore('ff_failing_nested_3hop');

        config([
            'flowfield.fail_open' => true,
            'flowfield.cache.ttl' => 300,
            'flowfield.l1_cache' => true,
        ]);
        FlowFieldCache::resetMemoizedState();
        Log::shouldReceive('warning')->atLeast()->once();

        $orgs = CfgNestOrg::with([
            'customers' => fn ($q) => $q->withFlowFields('total_revenue'),
        ])->get();

        $totals = $orgs->map(fn (CfgNestOrg $o) => (float) $o->customers->sum(fn (CfgNestCustomer $c) => (float) $c->total_revenue))->all();
        $this->assertSame([350.0, 50.0], $totals);
    }

    public function test_nested_four_level_relay_autowarm_tagged_prefix_and_batch_defer(): void
    {
        [, , $c1, , , $o1, $l1] = $this->seedNestedHierarchy();

        config([
            'flowfield.auto_warm' => true,
            'flowfield.max_invalidation_depth' => 2,
            'flowfield.tag_based' => true,
            'flowfield.cache.prefix' => 'nest_ff',
        ]);
        FlowFieldCache::resetMemoizedState();
        Cache::store('array')->put('app:nest_keep', 'alive', 3600);

        // Creating lines in defer() propagates through pure relay CfgNestOrder to CfgNestCustomer and auto-warms.
        FlowFieldBatch::defer(function () use ($o1): void {
            CfgNestLine::create(['order_id' => $o1->id, 'amount' => 40]);
            CfgNestLine::create(['order_id' => $o1->id, 'amount' => 60]);
        });

        DB::flushQueryLog();
        DB::enableQueryLog();
        $warmRevenue = $c1->total_revenue;
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(200, $warmRevenue);
        $this->assertCount(0, $queries);
        $this->assertMatchesRegularExpression(
            "/^nest_ff:e[0-9a-f]{16}:testing:cfg_nest_customers:{$c1->id}:e[0-9a-f]{16}:total_revenue$/",
            FlowFieldCache::buildKey($c1, 'total_revenue'),
        );

        FlowFieldCache::flush();
        $this->assertNull(FlowFieldCache::get($c1, 'total_revenue'));
        $this->assertSame('alive', Cache::store('array')->get('app:nest_keep'));

        // Untagged mode + auto_warm: updating leaf amount propagates through pure relay and re-warms customer.
        config(['flowfield.tag_based' => false]);
        FlowFieldCache::resetMemoizedState();
        $l1->update(['amount' => 150]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $updatedRevenue = $c1->total_revenue;
        $afterUpdateQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(250, $updatedRevenue);
        $this->assertCount(0, $afterUpdateQueries);
    }

    public function test_nested_has_many_through_order_by_strategy_fallback_and_explicit_throw(): void
    {
        $this->seedNestedHierarchy();

        config(['flowfield.order_by_strategy' => 'join']);
        $joinQuery = CfgNestCustomer::orderByFlowField('total_revenue', 'desc');
        $joinSql = strtolower($joinQuery->toSql());
        $this->assertStringContainsString('left join', $joinSql);
        $this->assertSame(['C2', 'C1', 'C3'], $joinQuery->pluck('name')->all());

        $explicitJoin = CfgNestCustomer::orderByFlowField('total_revenue', 'desc', 'join');
        $this->assertStringContainsString('left join', strtolower($explicitJoin->toSql()));
        $this->assertSame(['C2', 'C1', 'C3'], $explicitJoin->pluck('name')->all());
    }
}

class SpyConfigArrayStore extends ArrayStore
{
    public int $getCalls = 0;

    public int $putCalls = 0;

    public int $foreverCalls = 0;

    public mixed $lastTtl = null;

    private bool $inForever = false;

    public function resetCounters(): void
    {
        $this->getCalls = 0;
        $this->putCalls = 0;
        $this->foreverCalls = 0;
        $this->lastTtl = null;
    }

    public function get($key)
    {
        $this->getCalls++;

        return parent::get($key);
    }

    public function put($key, $value, $seconds)
    {
        if (! $this->inForever) {
            $this->putCalls++;
            $this->lastTtl = $seconds;
        }

        return parent::put($key, $value, $seconds);
    }

    public function forever($key, $value)
    {
        $this->foreverCalls++;
        $this->inForever = true;

        try {
            return parent::forever($key, $value);
        } finally {
            $this->inForever = false;
        }
    }
}

class FailingConfigArrayStore extends ArrayStore
{
    public function get($key)
    {
        throw new RuntimeException('Simulated cache read outage');
    }

    public function put($key, $value, $seconds)
    {
        throw new RuntimeException('Simulated cache write outage');
    }

    public function forever($key, $value)
    {
        throw new RuntimeException('Simulated cache write outage');
    }

    public function forget($key)
    {
        throw new RuntimeException('Simulated cache forget outage');
    }
}

class CfgOrg extends Model
{
    use HasFlowFields;

    protected $table = 'cfg_orgs';

    protected $guarded = [];

    public function orders()
    {
        return $this->hasMany(CfgOrder::class, 'org_id');
    }

    #[FlowField(method: 'count', relation: 'orders')]
    protected function orderCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class CfgOrder extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    protected $table = 'cfg_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        CfgOrg::class => 'org_id',
    ];

    public function lines()
    {
        return $this->hasMany(CfgLine::class, 'order_id');
    }

    #[FlowField(method: 'sum', relation: 'lines', column: 'amount')]
    protected function total(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class CfgLine extends Model
{
    use InvalidatesFlowFields;

    protected $table = 'cfg_lines';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        CfgOrder::class => 'order_id',
    ];
}

class CfgNestOrg extends Model
{
    protected $table = 'cfg_nest_orgs';

    protected $guarded = [];

    public function customers(): HasMany
    {
        return $this->hasMany(CfgNestCustomer::class, 'org_id');
    }
}

class CfgNestCustomer extends Model
{
    use HasFlowFields;

    protected $table = 'cfg_nest_customers';

    protected $guarded = [];

    public function orderLines(): HasManyThrough
    {
        return $this->hasManyThrough(CfgNestLine::class, CfgNestOrder::class, 'customer_id', 'order_id');
    }

    #[FlowField(method: 'sum', relation: 'orderLines', column: 'amount')]
    protected function totalRevenue(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class CfgNestOrder extends Model
{
    use InvalidatesFlowFields;

    protected $table = 'cfg_nest_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        CfgNestCustomer::class => 'customer_id',
    ];
}

class CfgNestLine extends Model
{
    use InvalidatesFlowFields;

    protected $table = 'cfg_nest_lines';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        CfgNestOrder::class => 'order_id',
    ];
}
