<?php

namespace Schtzie\FlowField\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use RuntimeException;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class FlowFieldCacheChunkingTest extends TestCase
{
    /** @var array<int, array<int, string>> */
    private array $manyCalls = [];

    private int $flushCalls = 0;

    private int $foreverCalls = 0;

    private int $putCalls = 0;

    /** @var array<int, string> */
    private array $getCalls = [];

    /** @var array<int, string> */
    private array $dropKeys = [];

    private ?int $throwOnManyCall = null;

    private bool $throwOnFlush = false;

    private bool $throwOnWrite = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manyCalls = [];
        $this->flushCalls = 0;
        $this->foreverCalls = 0;
        $this->putCalls = 0;
        $this->getCalls = [];
        $this->dropKeys = [];
        $this->throwOnManyCall = null;
        $this->throwOnFlush = false;
        $this->throwOnWrite = false;

        $test = $this;

        Cache::extend('chunk_spy', function () use ($test) {
            $store = new class($test) extends ArrayStore
            {
                public function __construct(private readonly FlowFieldCacheChunkingTest $test)
                {
                    parent::__construct();
                }

                public function get($key): mixed
                {
                    $this->test->recordGet((string) $key);

                    return parent::get($key);
                }

                public function many(array $keys): array
                {
                    return $this->test->interceptMany($keys, parent::many($keys));
                }

                public function put($key, $value, $seconds): bool
                {
                    $this->test->recordPut();

                    return parent::put($key, $value, $seconds);
                }

                public function forever($key, $value): bool
                {
                    $this->test->recordForever();

                    return parent::forever($key, $value);
                }

                public function flush(): bool
                {
                    $this->test->recordFlush();

                    return parent::flush();
                }
            };

            return Cache::repository($store);
        });

        config([
            'cache.stores.chunk_spy' => ['driver' => 'chunk_spy'],
            'flowfield.cache.store' => 'chunk_spy',
            'flowfield.cache.batch_size' => 100,
            'flowfield.l1_cache' => false,
            'flowfield.fail_open' => false,
        ]);
        FlowFieldCache::resetMemoizedState();
    }

    protected function tearDown(): void
    {
        FlowFieldCache::resetMemoizedState();

        parent::tearDown();
    }

    public function recordGet(string $key): void
    {
        $this->getCalls[] = $key;
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function interceptMany(array $keys, array $values): array
    {
        $this->manyCalls[] = $keys;
        $callNumber = count($this->manyCalls);

        if ($this->throwOnManyCall === $callNumber) {
            throw new RuntimeException('Chunk 2 down');
        }

        foreach ($this->dropKeys as $dropped) {
            unset($values[$dropped]);
        }

        return $values;
    }

    public function recordPut(): void
    {
        $this->putCalls++;

        if ($this->throwOnWrite) {
            throw new RuntimeException('Write unavailable');
        }
    }

    public function recordForever(): void
    {
        $this->foreverCalls++;

        if ($this->throwOnWrite) {
            throw new RuntimeException('Forever unavailable');
        }
    }

    public function recordFlush(): void
    {
        $this->flushCalls++;

        if ($this->throwOnFlush) {
            throw new RuntimeException('DynamoDb does not support flushing an entire table.');
        }
    }

    public function test_get_multiple_chunked_splits_boundary_sizes(): void
    {
        $method = new ReflectionMethod(FlowFieldCache::class, 'getMultipleChunked');

        foreach ([
            99 => [99],
            100 => [100],
            101 => [100, 1],
            250 => [100, 100, 50],
        ] as $total => $expectedChunks) {
            $this->manyCalls = [];
            $keys = array_map(static fn (int $i): string => "k:{$i}", range(1, $total));
            $result = $method->invoke(null, $keys, '__miss__');

            $this->assertSame($expectedChunks, array_map('count', $this->manyCalls));
            $this->assertCount($total, $result);
            $this->assertSame('__miss__', $result['k:1']);
            $this->assertSame('__miss__', $result["k:{$total}"]);
        }
    }

    public function test_custom_and_invalid_batch_size_values(): void
    {
        $method = new ReflectionMethod(FlowFieldCache::class, 'getMultipleChunked');
        $keys = array_map(static fn (int $i): string => "k:{$i}", range(1, 60));

        config(['flowfield.cache.batch_size' => 25]);
        $this->manyCalls = [];
        $method->invoke(null, $keys, '__miss__');
        $this->assertSame([25, 25, 10], array_map('count', $this->manyCalls));

        config(['flowfield.cache.batch_size' => 0]);
        $this->manyCalls = [];
        $method->invoke(null, ['a', 'b'], '__miss__');
        $this->assertSame([1, 1], array_map('count', $this->manyCalls));

        config(['flowfield.cache.batch_size' => -5]);
        $this->manyCalls = [];
        $method->invoke(null, ['a', 'b'], '__miss__');
        $this->assertSame([1, 1], array_map('count', $this->manyCalls));

        config(['flowfield.cache.batch_size' => 'invalid']);
        $this->manyCalls = [];
        $method->invoke(null, $keys, '__miss__');
        $this->assertSame([60], array_map('count', $this->manyCalls));
    }

    public function test_unprocessed_keys_style_dropped_item_keys_recompute_only_dropped_models(): void
    {
        $customers = [];
        for ($i = 1; $i <= 5; $i++) {
            $c = TestCustomer::create(['name' => "U{$i}"]);
            TestEntry::withoutEvents(fn () => TestEntry::create([
                'customer_id' => $c->id,
                'amount' => $i * 10,
                'type' => 'invoice',
            ]));
            $customers[] = $c;
        }

        FlowFieldCache::warmBatch($customers, ['balance'], false);
        FlowFieldCache::flushL1();

        $droppedKey1 = FlowFieldCache::buildKey($customers[1], 'balance');
        $droppedKey2 = FlowFieldCache::buildKey($customers[3], 'balance');
        $this->dropKeys = [$droppedKey1, $droppedKey2];

        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch($customers, ['balance'], true);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertSame([$customers[1]->id, $customers[3]->id], $queries[0]['bindings']);

        $this->dropKeys = [];
        foreach ($customers as $idx => $c) {
            $this->assertEquals(($idx + 1) * 10, (float) FlowFieldCache::get($c, 'balance'));
        }
    }

    public function test_dropped_root_epoch_rechecks_via_single_get_before_rotating(): void
    {
        $customers = [
            TestCustomer::create(['name' => 'R1']),
            TestCustomer::create(['name' => 'R2']),
            TestCustomer::create(['name' => 'R3']),
        ];

        FlowFieldCache::warmBatch($customers, ['balance'], false);
        FlowFieldCache::flushL1();

        $rootEpochKey = 'flowfield:__epoch__:root';
        $originalRoot = Cache::store('chunk_spy')->get($rootEpochKey);
        $this->dropKeys = [$rootEpochKey];
        $this->getCalls = [];

        FlowFieldCache::warmBatch($customers, ['balance'], true);

        // Dropped root epoch triggered single-key ensureEpoch() get() instead of silently rotating root.
        $this->assertContains($rootEpochKey, $this->getCalls);
        $this->assertSame($originalRoot, Cache::store('chunk_spy')->get($rootEpochKey));
    }

    public function test_dropped_entity_epoch_recomputes_only_affected_model(): void
    {
        $customers = [
            TestCustomer::create(['name' => 'E1']),
            TestCustomer::create(['name' => 'E2']),
            TestCustomer::create(['name' => 'E3']),
        ];

        FlowFieldCache::warmBatch($customers, ['balance'], false);
        FlowFieldCache::flushL1();

        $this->dropKeys = ["flowfield:__epoch__:testing:test_customers:{$customers[1]->id}"];

        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch($customers, ['balance'], true);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertSame([$customers[1]->id], $queries[0]['bindings']);
    }

    public function test_mid_chunk_exception_respects_fail_open_and_skips_write_storm(): void
    {
        $method = new ReflectionMethod(FlowFieldCache::class, 'readManyFromCache');
        $customer = TestCustomer::create(['name' => 'MidChunk']);
        $keyModels = [];

        for ($i = 1; $i <= 150; $i++) {
            $keyModels["k:{$i}"] = $customer;
        }

        // Put chunk 1 keys so chunk 1 returns hits before chunk 2 throws.
        Cache::store('chunk_spy')->put('k:1', 123, 60);

        $this->throwOnManyCall = 2;
        $this->putCalls = 0;
        $this->foreverCalls = 0;
        config(['flowfield.fail_open' => true]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'readMany'));

        $readFailed = false;
        $results = $method->invokeArgs(null, [$keyModels, &$readFailed]);

        $this->assertTrue($readFailed);
        $this->assertSame(0, $this->putCalls);
        $this->assertSame(0, $this->foreverCalls);
        $this->assertSame('__flowfield_miss__', $results['k:150']);

        // fail_open: false rethrows mid-chunk exception.
        $this->manyCalls = [];
        $this->throwOnManyCall = 2;
        config(['flowfield.fail_open' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Chunk 2 down');
        $readFailed = false;
        $method->invokeArgs(null, [$keyModels, &$readFailed]);
    }

    public function test_flush_never_calls_store_flush_and_preserves_unrelated_keys(): void
    {
        $customer = TestCustomer::create(['name' => 'DynamoFlush']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 75,
            'type' => 'invoice',
        ]));

        Cache::store('chunk_spy')->put('app:keep', 'alive', 300);
        $this->assertEquals(75, (float) $customer->balance);

        $this->throwOnFlush = true;
        $this->flushCalls = 0;
        $this->foreverCalls = 0;

        FlowFieldCache::flush();

        $this->assertSame(0, $this->flushCalls);
        $this->assertSame(1, $this->foreverCalls);
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertSame('alive', Cache::store('chunk_spy')->get('app:keep'));
    }

    public function test_warm_batch_short_circuits_on_first_write_failure(): void
    {
        $customers = [];
        for ($i = 1; $i <= 5; $i++) {
            $customers[] = TestCustomer::create(['name' => "W{$i}"]);
        }

        // Case 1: onlyMissing: false, fail_open: true -> 1 warning, 1 write attempt.
        $this->throwOnWrite = true;
        $this->putCalls = 0;
        $this->foreverCalls = 0;
        config(['flowfield.fail_open' => true]);

        Log::shouldReceive('warning')->once();
        FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], false);
        $this->assertSame(1, $this->putCalls + $this->foreverCalls);

        // Case 2: onlyMissing: true (reads succeed), fail_open: true -> 1 warning, 1 write attempt.
        $this->putCalls = 0;
        $this->foreverCalls = 0;
        Log::shouldReceive('warning')->once();
        FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], true);
        $this->assertSame(1, $this->putCalls + $this->foreverCalls);

        // Case 3: fail_open: false rethrows on first write.
        $this->putCalls = 0;
        $this->foreverCalls = 0;
        config(['flowfield.fail_open' => false]);
        $this->expectException(RuntimeException::class);
        FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], false);
    }

    public function test_custom_prefix_encoding_tag_based_noop_and_value_fidelity(): void
    {
        config([
            'flowfield.cache.prefix' => 'erp:v1%prod',
            'flowfield.l1_cache' => true,
            'flowfield.tag_based' => false,
            'flowfield.cache.ttl' => 300,
        ]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'Fidelity']);
        Cache::store('chunk_spy')->put('app:keep', 'alive', 300);

        $key = FlowFieldCache::buildKey($customer, 'balance');
        $this->assertMatchesRegularExpression(
            '/^erp%3Av1%25prod:e[0-9a-f]{16}:testing:test_customers:'.$customer->id.':e[0-9a-f]{16}:balance$/',
            $key
        );
        $this->assertCount(7, explode(':', $key));

        // Exact round-trip fidelity including epoch-shaped string, 0, 0.0, false, float, and L1 null.
        foreach ([0, 0.0, false, 1234.56789, null, 'e0123456789abcdef'] as $value) {
            FlowFieldCache::put($customer, 'balance', $value);
            $this->assertSame($value, FlowFieldCache::get($customer, 'balance'));
        }

        // Single-field invalidate clears only that field in L1.
        FlowFieldCache::put($customer, 'entry_count', 7);
        FlowFieldCache::invalidate(TestCustomer::class, $customer->id, 'balance');
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertSame(7, FlowFieldCache::get($customer, 'entry_count'));

        // flush() preserves unrelated app key.
        FlowFieldCache::flush();
        $this->assertNull(FlowFieldCache::get($customer, 'entry_count'));
        $this->assertSame('alive', Cache::store('chunk_spy')->get('app:keep'));
    }

    public function test_falsy_values_skip_sql_with_l1_off_and_null_hits_l1_only(): void
    {
        $customer = TestCustomer::create(['name' => 'EmptyFidelity']);

        // l1_cache: false -> 0 and false still hit L2 with 0 SQL queries.
        config(['flowfield.l1_cache' => false, 'flowfield.cache.ttl' => null]);
        FlowFieldCache::warmBatch([$customer], ['balance', 'has_entries'], false);

        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch([$customer], ['balance', 'has_entries'], true);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $queries);

        // l1_cache: true -> null hits L1 with 0 SQL queries on repeat warmBatch(onlyMissing: true).
        config(['flowfield.l1_cache' => true]);
        FlowFieldCache::warmBatch([$customer], ['latest_entry_type_inline'], false);

        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch([$customer], ['latest_entry_type_inline'], true);
        $l1NullQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $l1NullQueries);
    }

    public function test_remember_and_warm_batch_preserve_epochs_and_siblings_on_dropped_keys(): void
    {
        $c1 = TestCustomer::create(['name' => 'Keep1']);
        $c2 = TestCustomer::create(['name' => 'Keep2']);
        TestEntry::withoutEvents(function () use ($c1, $c2): void {
            TestEntry::create(['customer_id' => $c1->id, 'amount' => 10, 'type' => 'invoice']);
            TestEntry::create(['customer_id' => $c2->id, 'amount' => 20, 'type' => 'invoice']);
        });

        FlowFieldCache::warmBatch([$c1, $c2], ['balance', 'entry_count'], false);
        FlowFieldCache::flushL1();

        $rootEpochKey = 'flowfield:__epoch__:root';
        $c1EntityEpochKey = "flowfield:__epoch__:testing:test_customers:{$c1->id}";
        $c2EntityEpochKey = "flowfield:__epoch__:testing:test_customers:{$c2->id}";
        $origRoot = Cache::store('chunk_spy')->get($rootEpochKey);
        $origC1Epoch = Cache::store('chunk_spy')->get($c1EntityEpochKey);
        $origC2Epoch = Cache::store('chunk_spy')->get($c2EntityEpochKey);

        // remember() with dropped rootEpochKey keeps root epoch and sibling customer caches warm.
        $this->dropKeys = [$rootEpochKey];
        $this->getCalls = [];
        $this->assertEquals(10, (float) $c1->balance);
        $this->assertSame($origRoot, Cache::store('chunk_spy')->get($rootEpochKey));
        $this->dropKeys = [];
        $this->assertEquals(20, (float) FlowFieldCache::get($c2, 'balance'));

        // remember() with dropped entityEpochKey preserves original entity epoch and warm sibling field.
        FlowFieldCache::flushL1();
        $this->dropKeys = [$c1EntityEpochKey];
        $this->assertEquals(10, (float) $c1->balance);
        $this->assertSame($origC1Epoch, Cache::store('chunk_spy')->get($c1EntityEpochKey));
        $this->dropKeys = [];
        $this->assertSame(1, FlowFieldCache::get($c1, 'entry_count'));

        // warmBatch(onlyMissing: true) with dropped entityEpochKey preserves original entity epoch and warm sibling field.
        FlowFieldCache::flushL1();
        $this->dropKeys = [$c2EntityEpochKey];
        FlowFieldCache::warmBatch([$c1, $c2], ['balance'], true);
        $this->assertSame($origC2Epoch, Cache::store('chunk_spy')->get($c2EntityEpochKey));
        $this->dropKeys = [];
        $this->assertSame(1, FlowFieldCache::get($c2, 'entry_count'));
    }

    public function test_get_multiple_chunked_deduplicates_keys_and_caps_dynamodb_at_100(): void
    {
        $method = new ReflectionMethod(FlowFieldCache::class, 'getMultipleChunked');

        $this->manyCalls = [];
        $duped = ['k:a', 'k:b', 'k:a', 'k:1', 'k:b'];
        $result = $method->invoke(null, $duped, '__miss__');
        $this->assertSame(['k:a', 'k:b', 'k:1'], $this->manyCalls[0]);
        $this->assertCount(3, $result);

        $ddbChunks = [];
        $ddbMock = new class($ddbChunks) extends DynamoDbStore
        {
            public function __construct(public array &$chunks) {}

            public function many(array $keys): array
            {
                $this->chunks[] = count($keys);

                return array_fill_keys($keys, null);
            }
        };

        Cache::extend('ddb_get_mock', fn () => Cache::repository($ddbMock));
        config([
            'cache.stores.ddb_get_mock' => ['driver' => 'ddb_get_mock'],
            'flowfield.cache.store' => 'ddb_get_mock',
            'flowfield.cache.batch_size' => 250,
        ]);
        FlowFieldCache::resetMemoizedState();

        $keys = array_map(static fn (int $i): string => "k:{$i}", range(1, 225));
        $method->invoke(null, $keys, '__miss__');
        $this->assertSame([100, 100, 25], $ddbChunks);
    }
}
