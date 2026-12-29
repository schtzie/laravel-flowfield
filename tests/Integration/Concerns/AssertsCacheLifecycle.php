<?php

namespace Schtzie\FlowField\Tests\Integration\Concerns;

use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Schtzie\FlowField\Support\FlowFieldCache;
use Throwable;

trait AssertsCacheLifecycle
{
    /**
     * Name of the base unwrapped Laravel cache store (e.g. 'it_dynamodb', 'it_mongodb').
     */
    abstract protected function cacheStoreName(): string;

    /**
     * @return class-string<Model>
     */
    abstract protected function customerClass(): string;

    abstract protected function createCustomer(string $name): Model;

    abstract protected function createEntry(Model $customer, int|float $amount, bool $withEvents = true): Model;

    /**
     * Configure optional FLOWFIELD_IT_DB_DRIVER (defaults to SQLite :memory: when unset/sqlite).
     *
     * @param  mixed  $app
     */
    protected function configureItDatabase(mixed $app): string
    {
        $driver = strtolower(trim((string) getenv('FLOWFIELD_IT_DB_DRIVER')));

        if ($driver === '' || $driver === 'sqlite') {
            $app['config']->set('database.default', 'testing');
            $app['config']->set('database.connections.testing', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ]);

            return 'sqlite';
        }

        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            throw new InvalidArgumentException(
                "Unsupported FLOWFIELD_IT_DB_DRIVER '{$driver}'. Expected: sqlite, mysql, mariadb, or pgsql."
            );
        }

        $isMysqlFamily = in_array($driver, ['mysql', 'mariadb'], true);
        $pdoExt = $isMysqlFamily ? 'pdo_mysql' : 'pdo_pgsql';

        if (! extension_loaded($pdoExt)) {
            throw new RuntimeException(
                "Extension '{$pdoExt}' is required for FLOWFIELD_IT_DB_DRIVER={$driver}."
            );
        }

        $host = (string) (getenv('FLOWFIELD_IT_DB_HOST') ?: '127.0.0.1');
        $port = (int) (getenv('FLOWFIELD_IT_DB_PORT') ?: ($isMysqlFamily ? 3306 : 5432));
        $database = (string) (getenv('FLOWFIELD_IT_DB_DATABASE') ?: 'flowfield_ci_test');
        $username = (string) (getenv('FLOWFIELD_IT_DB_USERNAME') ?: ($isMysqlFamily ? 'root' : 'postgres'));
        $password = (string) (getenv('FLOWFIELD_IT_DB_PASSWORD') ?: '');

        $app['config']->set('database.default', 'it_db');
        $app['config']->set('database.connections.it_db', $isMysqlFamily ? [
            'driver' => 'mysql',
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ] : [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
        ]);

        return $driver;
    }

    /**
     * Wrap an already-built inner Store under a distinct 'it_spy' driver name.
     *
     * Must be called AFTER driver setup (e.g. MongoStore::createTTLIndex()).
     */
    protected function registerCacheSpy(Store $inner, string $spyStoreName = 'it_spy'): Store
    {
        $spy = new class($inner) implements Store
        {
            /** @var array<int, int> */
            public array $manyChunkSizes = [];

            public int $flushCalls = 0;

            public function __construct(private readonly Store $inner) {}

            public function get($key)
            {
                return $this->inner->get($key);
            }

            public function many(array $keys)
            {
                $this->manyChunkSizes[] = count($keys);

                return $this->inner->many($keys);
            }

            public function put($key, $value, $seconds)
            {
                return $this->inner->put($key, $value, $seconds);
            }

            public function putMany(array $values, $seconds)
            {
                return $this->inner->putMany($values, $seconds);
            }

            public function increment($key, $value = 1)
            {
                return $this->inner->increment($key, $value);
            }

            public function decrement($key, $value = 1)
            {
                return $this->inner->decrement($key, $value);
            }

            public function forever($key, $value)
            {
                return $this->inner->forever($key, $value);
            }

            public function touch($key, $seconds)
            {
                return method_exists($this->inner, 'touch')
                    ? $this->inner->touch($key, $seconds)
                    : false;
            }

            public function forget($key)
            {
                return $this->inner->forget($key);
            }

            public function flush()
            {
                $this->flushCalls++;

                return $this->inner->flush();
            }

            public function getPrefix()
            {
                return $this->inner->getPrefix();
            }
        };

        $driverName = $spyStoreName.'_drv';
        Cache::extend($driverName, fn () => Cache::repository($spy));
        config([
            "cache.stores.{$spyStoreName}" => ['driver' => $driverName],
            'flowfield.cache.store' => $spyStoreName,
        ]);

        return $spy;
    }

    /**
     * Assert warmBatch(125 x 2) chunking across batch_size 100 and 25, falsy L2 hits, and partial invalidation.
     */
    protected function assertWarmBatch125ModelsLifecycle(string $labelPrefix, Store $spy): void
    {
        $customers = [];
        for ($i = 1; $i <= 125; $i++) {
            $c = $this->createCustomer("{$labelPrefix}{$i}");
            if ($i > 1) {
                $this->createEntry($c, $i * 10, false);
            }
            $customers[] = $c;
        }

        FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], false);

        // Empty model round-trip: 0 and false must hit L2 with 0 SQL.
        $this->assertNotNull(FlowFieldCache::get($customers[0], 'balance'));
        $this->assertEquals(0, (float) FlowFieldCache::get($customers[0], 'balance'));
        $this->assertFalse(FlowFieldCache::get($customers[0], 'has_entries'));

        $expectedChunksByBatchSize = [
            100 => [100, 26, 100, 100, 50],
            25 => [25, 25, 25, 25, 25, 1, 25, 25, 25, 25, 25, 25, 25, 25, 25, 25],
        ];

        foreach ($expectedChunksByBatchSize as $batchSize => $expectedChunks) {
            config(['flowfield.cache.batch_size' => $batchSize]);
            $spy->manyChunkSizes = [];

            DB::flushQueryLog();
            DB::enableQueryLog();
            FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], true);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertCount(0, $queries);
            $this->assertSame($expectedChunks, $spy->manyChunkSizes);
            $this->assertSame(376, array_sum($spy->manyChunkSizes));
            $this->assertLessThanOrEqual($batchSize, max($spy->manyChunkSizes));
        }

        // Invalidate exactly 5 models -> only those 5 IDs re-query SQL.
        $recomputeIds = array_map(fn (Model $c) => $c->getKey(), array_slice($customers, 10, 5));
        FlowFieldCache::invalidateMany($this->customerClass(), $recomputeIds);

        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], true);
        $partialQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $partialQueries);
        $this->assertSame($recomputeIds, $partialQueries[0]['bindings']);
    }

    /**
     * Assert single-field/entity/many invalidation, auto_warm, epoch flush canary survival, and ttl: 0.
     */
    protected function assertInvalidationEpochFlushTtlZeroPrefixAndAutoWarm(Store $spy, string $prefixedStoreName): void
    {
        $tok = bin2hex(random_bytes(3));
        $canaryKey = "app:it_keep_{$tok}";
        Cache::store($prefixedStoreName)->put($canaryKey, 'alive', 300);

        config([
            'flowfield.cache.store' => $prefixedStoreName,
            'flowfield.cache.prefix' => "ff:it%{$tok}",
        ]);
        FlowFieldCache::resetMemoizedState();

        $c1 = $this->createCustomer('C1');
        $c2 = $this->createCustomer('C2');
        $c3 = $this->createCustomer('C3');
        $this->createEntry($c1, 100, false);
        $this->createEntry($c2, 200, false);
        $this->createEntry($c3, 300, false);

        FlowFieldCache::warmBatch([$c1, $c2, $c3], ['balance', 'entry_count'], false);
        $this->assertStringContainsString("ff%3Ait%25{$tok}", FlowFieldCache::buildKey($c1, 'balance'));

        // Warm batch onlyMissing hits L2 with non-empty store prefix + encoded FlowField prefix.
        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch([$c1, $c2, $c3], ['balance', 'entry_count'], true);
        $prefixedWarmQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $prefixedWarmQueries);

        // Single-field invalidate preserves sibling field.
        FlowFieldCache::invalidate($this->customerClass(), $c1->getKey(), 'balance');
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertSame(1, FlowFieldCache::get($c1, 'entry_count'));

        // invalidateAll preserves sibling record.
        FlowFieldCache::invalidateAll($this->customerClass(), $c1->getKey());
        $this->assertNull(FlowFieldCache::get($c1, 'entry_count'));
        $this->assertEquals(200, (float) FlowFieldCache::get($c2, 'balance'));

        // invalidateMany deduplicates.
        FlowFieldCache::invalidateMany($this->customerClass(), [$c2->getKey(), $c2->getKey(), $c3->getKey()]);
        $this->assertNull(FlowFieldCache::get($c2, 'balance'));
        $this->assertNull(FlowFieldCache::get($c3, 'balance'));

        // auto_warm: true updates cache after commit with 0 SQL on subsequent read.
        config(['flowfield.auto_warm' => true]);
        $this->assertEquals(100, (float) $c1->balance);
        $this->createEntry($c1, 50, true);
        $this->assertEquals(150, (float) FlowFieldCache::get($c1, 'balance'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertEquals(150, (float) $c1->balance);
        $readQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $readQueries);

        // Epoch flush rotates root epoch without calling store->flush() and preserves canary.
        $spy->flushCalls = 0;
        FlowFieldCache::flush();
        $this->assertSame(0, $spy->flushCalls);
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertSame('alive', Cache::store($prefixedStoreName)->get($canaryKey));
        Cache::store($prefixedStoreName)->forget($canaryKey);

        // ttl: 0 bypasses cache completely.
        config(['flowfield.cache.ttl' => 0]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertEquals(150, (float) $c1->balance);
        $this->assertEquals(150, (float) $c1->balance);
        $liveQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertCount(2, $liveQueries);
    }

    /**
     * Assert L1 hit/eviction vs L2 visibility, and null cached value L1-hit vs L2-miss behavior.
     */
    protected function assertL1ParityAndNullValueBehavior(Store $spy): void
    {
        $customer = $this->createCustomer('L1Parity');
        $empty = $this->createCustomer('EmptyNull');
        $this->createEntry($customer, 120, false);

        // L1 enabled: repeat reads issue 0 many() calls and 0 SQL.
        config(['flowfield.l1_cache' => true]);
        FlowFieldCache::resetMemoizedState();
        $this->assertEquals(120, (float) $customer->balance);

        $spy->manyChunkSizes = [];
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertEquals(120, (float) $customer->balance);
        $l1Queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $l1Queries);
        $this->assertSame([], $spy->manyChunkSizes);

        // External L2 overwrite is hidden while L1 is warm, visible once L1 is flushed or disabled.
        $key = FlowFieldCache::buildKey($customer, 'balance');
        Cache::store($this->cacheStoreName())->put($key, 999, 300);
        $this->assertEquals(120, (float) FlowFieldCache::get($customer, 'balance'));

        FlowFieldCache::flushL1();
        $this->assertEquals(999, (float) FlowFieldCache::get($customer, 'balance'));

        config(['flowfield.l1_cache' => false]);
        Cache::store($this->cacheStoreName())->put($key, 777, 300);
        $this->assertEquals(777, (float) FlowFieldCache::get($customer, 'balance'));

        // invalidate() and flush() clear L1 when enabled.
        config(['flowfield.l1_cache' => true]);
        FlowFieldCache::resetMemoizedState();
        $this->assertEquals(777, (float) FlowFieldCache::get($customer, 'balance'));
        FlowFieldCache::invalidate($this->customerClass(), $customer->getKey(), 'balance');
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));

        $this->assertEquals(120, (float) $customer->balance);
        FlowFieldCache::flush();
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));

        // Cached null (empty-relation avg): hits L1 (0 SQL), misses L2 (1 SQL).
        FlowFieldCache::resetMemoizedState();
        $this->assertNull($empty->avg_amount);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertNull($empty->avg_amount);
        $nullL1Queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $nullL1Queries);

        FlowFieldCache::flushL1();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertNull($empty->avg_amount);
        $nullL2Queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $nullL2Queries);

        // Contrast with 0 and false hitting L2 with 0 SQL.
        FlowFieldCache::warmBatch([$empty], ['balance', 'has_entries'], false);
        FlowFieldCache::flushL1();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertEquals(0, (float) FlowFieldCache::get($empty, 'balance'));
        $this->assertFalse(FlowFieldCache::get($empty, 'has_entries'));
        $falsyL2Queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $falsyL2Queries);
    }

    /**
     * Assert transaction rollback leaves warm cache intact and auto_warm waits until afterCommit.
     */
    protected function assertTransactionRollbackAndAfterCommit(): void
    {
        config(['flowfield.auto_warm' => true, 'flowfield.l1_cache' => false]);
        $customer = $this->createCustomer('TxCustomer');
        $this->createEntry($customer, 100, false);

        $this->assertEquals(100, (float) $customer->balance);

        // Rolled-back write must leave warm cache intact.
        try {
            DB::transaction(function () use ($customer): void {
                $this->createEntry($customer, 500, true);
                throw new RuntimeException('expected rollback');
            });
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertEquals(100, (float) FlowFieldCache::get($customer, 'balance'));

        // Open transaction keeps old cached value pre-commit and warms post-commit.
        DB::beginTransaction();
        try {
            $this->createEntry($customer, 40, true);
            $this->assertEquals(100, (float) FlowFieldCache::get($customer, 'balance'));
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->assertEquals(140, (float) FlowFieldCache::get($customer, 'balance'));
    }

    /**
     * Assert flowfield:warm --missing --chunk=50 and flowfield:flush (--id and full) preserve canary.
     */
    protected function assertArtisanWarmMissingAndFlushCommands(Store $spy): void
    {
        $tok = bin2hex(random_bytes(3));
        $canaryKey = "app:it_cmd_keep_{$tok}";
        Cache::store($this->cacheStoreName())->put($canaryKey, 'alive', 300);

        $customers = [];
        for ($i = 1; $i <= 125; $i++) {
            $c = $this->createCustomer("Art{$i}");
            $this->createEntry($c, $i * 2, false);
            $customers[] = $c;
        }

        // Pre-warm first 10 models.
        FlowFieldCache::warmBatch(array_slice($customers, 0, 10), null, false);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $exitWarm = Artisan::call('flowfield:warm', [
            'model' => $this->customerClass(),
            '--missing' => true,
            '--chunk' => 50,
        ]);
        $firstWarmQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(0, $exitWarm);
        // 115 missing records across 3 chunks of <= 50 produce aggregate queries with <= 50 bindings each.
        // Dedupe across relation groups (e.g. entries + orderLines both query the same 115 missing IDs).
        $this->assertNotEmpty($firstWarmQueries);
        $queriedIds = [];
        foreach ($firstWarmQueries as $q) {
            if (str_contains(strtolower($q['query']), 'group by')) {
                $this->assertLessThanOrEqual(50, count($q['bindings']));
                foreach ($q['bindings'] as $binding) {
                    $queriedIds[(string) $binding] = true;
                }
            }
        }
        $prewarmedIds = array_map(fn (Model $c): string => (string) $c->getKey(), array_slice($customers, 0, 10));
        // Only the 115 missing IDs should be queried (never the 10 pre-warmed ones).
        $this->assertCount(115, $queriedIds);
        $this->assertSame([], array_values(array_intersect(array_keys($queriedIds), $prewarmedIds)));

        // Repeat --missing run must execute 0 aggregate queries.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $exitRepeat = Artisan::call('flowfield:warm', [
            'model' => $this->customerClass(),
            '--missing' => true,
            '--chunk' => 50,
        ]);
        $repeatQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(0, $exitRepeat);
        $groupByRepeat = array_filter($repeatQueries, fn (array $q) => str_contains(strtolower($q['query']), 'group by'));
        $this->assertCount(0, $groupByRepeat);

        // Single-ID flush preserves sibling record.
        $firstId = $customers[0]->getKey();
        $exitFlushOne = Artisan::call('flowfield:flush', [
            'model' => $this->customerClass(),
            '--id' => (string) $firstId,
        ]);
        $this->assertSame(0, $exitFlushOne);
        $this->assertNull(FlowFieldCache::get($customers[0], 'balance'));
        $this->assertEquals(4, (float) FlowFieldCache::get($customers[1], 'balance'));

        // Full model flush clears all records without calling store->flush() and keeps canary.
        $spy->flushCalls = 0;
        $exitFlushAll = Artisan::call('flowfield:flush', [
            'model' => $this->customerClass(),
        ]);
        $this->assertSame(0, $exitFlushAll);
        $this->assertSame(0, $spy->flushCalls);
        $this->assertNull(FlowFieldCache::get($customers[1], 'balance'));
        $this->assertSame('alive', Cache::store($this->cacheStoreName())->get($canaryKey));
        Cache::store($this->cacheStoreName())->forget($canaryKey);
    }

    /**
     * Assert fail_open: true falls back with warnings and fail_open: false throws Throwable.
     */
    protected function assertFailOpenAndFailClosed(string $brokenStoreName): void
    {
        $customer = $this->createCustomer('Offline');
        config([
            'flowfield.cache.store' => $brokenStoreName,
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')->atLeast()->once();
        $this->assertEquals(0, (float) $customer->balance);
        FlowFieldCache::warmBatch([$customer], ['balance'], true);
        FlowFieldCache::flush();

        config(['flowfield.fail_open' => false]);
        FlowFieldCache::resetMemoizedState();

        $this->expectException(Throwable::class);
        FlowFieldCache::get($customer, 'balance');
    }
}
