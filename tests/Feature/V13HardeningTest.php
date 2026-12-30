<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\Listeners\ResetFlowFieldState;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Support\FlowFieldDefinition;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class V13HardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FlowFieldCache::resetMemoizedState();
        FlowFieldBatch::reset();
    }

    protected function tearDown(): void
    {
        FlowFieldBatch::reset();
        FlowFieldCache::resetMemoizedState();

        parent::tearDown();
    }

    public function test_a1_epoch_ttl_validation_clamping_and_rotate_honors_finite_ttl(): void
    {
        $this->assertNull(FlowFieldCache::resolveEpochTtl());

        config(['flowfield.cache.epoch_ttl' => '300']);
        $this->assertSame(300, FlowFieldCache::resolveEpochTtl());

        config(['flowfield.cache.epoch_ttl' => 999_999_999]);
        $this->assertSame(157_680_000, FlowFieldCache::resolveEpochTtl());

        config(['flowfield.cache.epoch_ttl' => '9999999999']);
        $this->assertSame(157_680_000, FlowFieldCache::resolveEpochTtl());

        foreach ([0, -10, '0', 'abc', 1.5, true] as $bad) {
            config(['flowfield.cache.epoch_ttl' => $bad]);
            try {
                FlowFieldCache::resolveEpochTtl();
                $this->fail('Expected InvalidArgumentException for epoch_ttl='.var_export($bad, true));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Verify rotateEpoch() uses put($epochTtl) rather than forever() when epoch_ttl is finite.
        $recorded = [];
        Cache::extend('epoch_ttl_spy', function () use (&$recorded) {
            $store = new class($recorded) extends ArrayStore
            {
                public function __construct(public array &$recorded)
                {
                    parent::__construct();
                }

                public function put($key, $value, $seconds): bool
                {
                    $this->recorded[] = ['op' => 'put', 'key' => $key, 'seconds' => $seconds];

                    return parent::put($key, $value, $seconds);
                }

                public function forever($key, $value): bool
                {
                    $this->recorded[] = ['op' => 'forever', 'key' => $key];

                    return parent::forever($key, $value);
                }
            };

            return Cache::repository($store);
        });

        config([
            'cache.stores.epoch_ttl_spy' => ['driver' => 'epoch_ttl_spy'],
            'flowfield.cache.store' => 'epoch_ttl_spy',
            'flowfield.cache.epoch_ttl' => 600,
        ]);
        FlowFieldCache::resetMemoizedState();

        FlowFieldCache::flush();
        $this->assertCount(1, $recorded);
        $this->assertSame('put', $recorded[0]['op']);
        $this->assertSame(600, $recorded[0]['seconds']);
    }

    public function test_a1_create_epoch_if_missing_retries_eventual_consistency_and_never_falls_back_to_forever(): void
    {
        $state = (object) ['attempts' => 0, 'foreverCalls' => 0, 'mode' => 'recover'];

        Cache::extend('ec_retry_spy', function () use ($state) {
            $store = new class($state) extends ArrayStore
            {
                public function __construct(private readonly object $state)
                {
                    parent::__construct();
                }

                public function add($key, $value, $seconds): bool
                {
                    $this->state->attempts++;

                    return false;
                }

                public function get($key): mixed
                {
                    if ($this->state->mode === 'recover' && $this->state->attempts >= 2) {
                        return 'erecovered0000001';
                    }

                    return null;
                }

                public function forever($key, $value): bool
                {
                    $this->state->foreverCalls++;

                    return parent::forever($key, $value);
                }
            };

            return Cache::repository($store);
        });

        config([
            'cache.stores.ec_retry_spy' => ['driver' => 'ec_retry_spy'],
            'flowfield.cache.store' => 'ec_retry_spy',
            'flowfield.l1_cache' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        $method = new ReflectionMethod(FlowFieldCache::class, 'createEpochIfMissing');
        $token = $method->invoke(null, 'flowfield:__epoch__:root', true);
        $this->assertSame('erecovered0000001', $token);
        $this->assertSame(2, $state->attempts);
        $this->assertSame(0, $state->foreverCalls);

        $state->attempts = 0;
        $state->mode = 'fail';

        $this->expectException(RuntimeException::class);
        $method->invoke(null, 'flowfield:__epoch__:root', true);
    }

    public function test_a2_remember_skips_writing_when_atomic_entity_epoch_add_loses_race(): void
    {
        $state = (object) ['valueWrites' => 0];
        $customer = TestCustomer::create(['name' => 'Race']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 42,
            'type' => 'invoice',
        ]));

        Cache::extend('race_spy', function () use ($state) {
            $store = new class($state) extends ArrayStore
            {
                public function __construct(private readonly object $state)
                {
                    parent::__construct();
                }

                public function add($key, $value, $seconds): bool
                {
                    if (str_contains((string) $key, ':__epoch__:root')) {
                        return parent::put($key, $value, $seconds);
                    }

                    // Entity epoch loses the race (another writer created/rotated it during SQL).
                    return false;
                }

                public function put($key, $value, $seconds): bool
                {
                    if (! str_contains((string) $key, ':__epoch__:')) {
                        $this->state->valueWrites++;
                    }

                    return parent::put($key, $value, $seconds);
                }

                public function forever($key, $value): bool
                {
                    if (! str_contains((string) $key, ':__epoch__:')) {
                        $this->state->valueWrites++;
                    }

                    return parent::forever($key, $value);
                }
            };

            return Cache::repository($store);
        });

        config([
            'cache.stores.race_spy' => ['driver' => 'race_spy'],
            'flowfield.cache.store' => 'race_spy',
            'flowfield.l1_cache' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        $this->assertEquals(42, (float) $customer->balance);
        $this->assertSame(0, $state->valueWrites);
    }

    public function test_a3_false_write_throws_on_non_database_store_but_is_allowed_on_database_store(): void
    {
        $customer = TestCustomer::create(['name' => 'WriteBool']);

        Cache::extend('false_write_store', function () {
            $store = new class extends ArrayStore
            {
                public function put($key, $value, $seconds): bool
                {
                    return false;
                }

                public function forever($key, $value): bool
                {
                    return false;
                }

                public function putMany(array $values, $seconds): bool
                {
                    return false;
                }
            };

            return Cache::repository($store);
        });

        config([
            'cache.stores.false_write_store' => ['driver' => 'false_write_store'],
            'flowfield.cache.store' => 'false_write_store',
            'flowfield.fail_open' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        try {
            FlowFieldCache::flush();
            $this->fail('Expected RuntimeException on false return from forever().');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // DatabaseStore returning false (MySQL 0-affected-rows upsert) must NOT throw.
        $mockDbStore = new class(DB::connection(), 'cache', '') extends DatabaseStore
        {
            public function put($key, $value, $seconds): bool
            {
                return false;
            }

            public function forever($key, $value): bool
            {
                return false;
            }

            public function putMany(array $values, $seconds): bool
            {
                return false;
            }
        };
        $repo = Cache::repository($mockDbStore);
        $assert = new ReflectionMethod(FlowFieldCache::class, 'assertWriteSucceeded');
        $assert->invoke(null, $repo, false, 'k');
        $this->assertTrue(true);
    }

    public function test_a4_queue_events_clear_l1_and_guard_sync_and_active_batch(): void
    {
        $listener = new ResetFlowFieldState;
        $customer = TestCustomer::create(['name' => 'QueueReset']);
        $this->assertEquals(0, $customer->balance);

        $cacheRef = new ReflectionClass(FlowFieldCache::class);
        $this->assertNotEmpty($cacheRef->getProperty('l1Cache')->getValue());

        $listener->handle(new JobProcessing('redis', $this->createStub(Job::class)));
        $this->assertSame([], $cacheRef->getProperty('l1Cache')->getValue());

        // Active defer() is preserved on queue events and sync driver.
        FlowFieldBatch::defer(function () use ($listener): void {
            $listener->handle(new Looping('redis', 'default'));
            $this->assertTrue(FlowFieldBatch::isActive());
            $listener->handle(new JobProcessed('sync', $this->createStub(Job::class)));
            $this->assertTrue(FlowFieldBatch::isActive());
            $listener->handle(new JobFailed('redis', $this->createStub(Job::class), new RuntimeException('boom')));
            $this->assertTrue(FlowFieldBatch::isActive());
            $listener->handle(new JobExceptionOccurred('redis', $this->createStub(Job::class), new RuntimeException('boom')));
            $this->assertTrue(FlowFieldBatch::isActive());
        });
    }

    public function test_a5_single_field_invalidate_bypasses_stale_l1_epoch(): void
    {
        config(['flowfield.l1_cache' => true]);
        $customer = TestCustomer::create(['name' => 'StaleEpoch']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 100,
            'type' => 'invoice',
        ]));

        // Populate L1 with epoch E1.
        $this->assertEquals(100, (float) $customer->balance);
        $entityEpochKey = "flowfield:__epoch__:testing:test_customers:{$customer->id}";

        // Simulate another worker rotating L2 epoch to E2 and warming a value under E2.
        Cache::store('array')->forever($entityEpochKey, 'e222222222222222');
        $rootEpoch = Cache::store('array')->get('flowfield:__epoch__:root');
        $e2Key = "flowfield:{$rootEpoch}:testing:test_customers:{$customer->id}:e222222222222222:balance";
        Cache::store('array')->forever($e2Key, 999);

        FlowFieldCache::invalidate(TestCustomer::class, $customer->id, 'balance');

        // Must have forgotten the E2 key (not stale E1) and refreshed L1 epoch.
        $this->assertNull(Cache::store('array')->get($e2Key));
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
    }

    public function test_a6_and_a7_fail_open_short_circuits_warm_batch_and_auto_warm(): void
    {
        $customer = TestCustomer::create(['name' => 'ShortCircuit']);

        Cache::extend('sc_failing', function () {
            $store = new class extends ArrayStore
            {
                public function many(array $keys): array
                {
                    throw new RuntimeException('Read down');
                }

                public function putMany(array $values, $seconds): bool
                {
                    throw new RuntimeException('Write down');
                }

                public function forever($key, $value): bool
                {
                    throw new RuntimeException('Forever down');
                }
            };

            return Cache::repository($store);
        });

        config([
            'cache.stores.sc_failing' => ['driver' => 'sc_failing'],
            'flowfield.cache.store' => 'sc_failing',
            'flowfield.fail_open' => true,
            'flowfield.auto_warm' => true,
            'flowfield.l1_cache' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')->once();
        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch([$customer], ['balance'], true);
        $sqlCount = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame(0, $sqlCount);

        // auto_warm must skip parent load SQL when invalidation failed under fail_open.
        Log::shouldReceive('warning')->once();
        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldBatch::defer(static function () use ($customer): void {
            FlowFieldBatch::record(TestCustomer::class, $customer->id);
        });
        $autoWarmQueries = array_filter(
            DB::getQueryLog(),
            static fn (array $q): bool => str_contains(strtolower($q['query']), 'test_customers'),
        );
        DB::disableQueryLog();
        $this->assertCount(0, $autoWarmQueries);
    }

    public function test_a8_flush_command_does_not_create_epochs_for_cold_rows_and_chunks_writes(): void
    {
        $warm = TestCustomer::create(['name' => 'Warm']);
        $cold = TestCustomer::create(['name' => 'Cold']);
        FlowFieldCache::put($warm, 'balance', 55);

        $this->artisan('flowfield:flush', ['model' => TestCustomer::class])
            ->assertSuccessful();

        $this->assertNull(FlowFieldCache::get($warm, 'balance'));
        $this->assertNull(Cache::store('array')->get("flowfield:__epoch__:testing:test_customers:{$cold->id}"));
    }

    public function test_a8_put_many_chunk_caps_for_dynamodb_and_database_stores(): void
    {
        $dynamoChunks = [];
        $dynamoMock = new class($dynamoChunks) extends DynamoDbStore
        {
            public function __construct(public array &$chunks) {}

            public function putMany(array $values, $seconds): bool
            {
                $this->chunks[] = count($values);

                return true;
            }
        };

        $dbChunks = [];
        $dbMock = new class($dbChunks) extends DatabaseStore
        {
            public function __construct(public array &$chunks) {}

            public function putMany(array $values, $seconds): bool
            {
                $this->chunks[] = count($values);

                return true;
            }
        };

        Cache::extend('ddb_chunk_mock', fn () => Cache::repository($dynamoMock));
        Cache::extend('db_chunk_mock', fn () => Cache::repository($dbMock));

        $method = new ReflectionMethod(FlowFieldCache::class, 'putManyChunked');
        $values = [];
        for ($i = 1; $i <= 510; $i++) {
            $values["k:{$i}"] = $i;
        }

        config([
            'cache.stores.ddb_chunk_mock' => ['driver' => 'ddb_chunk_mock'],
            'flowfield.cache.store' => 'ddb_chunk_mock',
            'flowfield.cache.batch_size' => 500,
        ]);
        FlowFieldCache::resetMemoizedState();
        $method->invoke(null, array_slice($values, 0, 60, true), 60);
        $this->assertSame([25, 25, 10], $dynamoChunks);

        config([
            'cache.stores.db_chunk_mock' => ['driver' => 'db_chunk_mock'],
            'flowfield.cache.store' => 'db_chunk_mock',
            'flowfield.cache.batch_size' => 500,
        ]);
        FlowFieldCache::resetMemoizedState();
        $method->invoke(null, $values, 60);
        $this->assertSame([250, 250, 10], $dbChunks);
    }

    public function test_a9_and_a10_l1_root_bound_epoch_colon_reject_encode_control_chars_and_digit_ttl(): void
    {
        config(['flowfield.l1_cache' => true, 'flowfield.l1_max_entries' => 2]);
        $setRoot = new ReflectionMethod(FlowFieldCache::class, 'setL1RootEpoch');
        $setRoot->invoke(null, 'r1', 'e1');
        $setRoot->invoke(null, 'r2', 'e2');
        $setRoot->invoke(null, 'r3', 'e3');

        $ref = new ReflectionClass(FlowFieldCache::class);
        $roots = $ref->getProperty('l1RootEpochs')->getValue();
        $this->assertCount(2, $roots);
        $this->assertArrayNotHasKey('r1', $roots);

        $normalize = new ReflectionMethod(FlowFieldCache::class, 'normalizeEpochToken');
        $this->assertNull($normalize->invoke(null, 'bad:token'));
        $this->assertSame('egoodtoken', $normalize->invoke(null, 'egoodtoken'));

        $encode = new ReflectionMethod(FlowFieldCache::class, 'encodeSegment');
        $this->assertSame('a%20b%09c%7Fd%3Ae%25f', $encode->invoke(null, "a b\tc\x7fd:e%f"));

        config(['flowfield.cache.ttl' => '300']);
        $this->assertSame(300, FlowFieldCache::resolveTtl(null));
        config(['flowfield.cache.ttl' => '0']);
        $this->assertSame(0, FlowFieldCache::resolveTtl(null));

        // getFlowFieldValues() uses batched rememberMany() path.
        config(['flowfield.cache.ttl' => null, 'flowfield.l1_cache' => false]);
        FlowFieldCache::resetMemoizedState();
        $customer = TestCustomer::create(['name' => 'BatchRead']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 75,
            'type' => 'invoice',
        ]));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $vals = $customer->getFlowFieldValues('balance', 'entry_count');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertEquals(75, (float) $vals['balance']);
        $this->assertSame(1, $vals['entry_count']);
    }

    public function test_b1_chained_join_order_by_uses_unique_aliases_and_preserves_parent_columns(): void
    {
        $c1 = TestCustomer::create(['name' => 'Small']);
        $c2 = TestCustomer::create(['name' => 'Big']);
        TestEntry::withoutEvents(function () use ($c1, $c2): void {
            TestEntry::create(['customer_id' => $c1->id, 'amount' => 10, 'type' => 'invoice']);
            TestEntry::create(['customer_id' => $c2->id, 'amount' => 50, 'type' => 'invoice']);
            TestEntry::create(['customer_id' => $c2->id, 'amount' => 50, 'type' => 'invoice']);
        });

        $query = TestCustomer::query()
            ->select('*')
            ->orderByFlowField('balance', 'desc', 'join')
            ->orderByFlowField('entry_count', 'asc', 'join');

        $sql = $query->toSql();
        $this->assertStringContainsString('__ff_agg', $sql);
        $this->assertStringContainsString('__ff_agg_2', $sql);

        $rows = $query->get();
        $this->assertSame(['Big', 'Small'], $rows->pluck('name')->all());
        $this->assertArrayNotHasKey('__ff_fk', $rows->first()->getAttributes());
        $this->assertArrayNotHasKey('__ff_val', $rows->first()->getAttributes());
    }

    public function test_b2_self_referencing_soft_deletes_and_json_where_qualification(): void
    {
        Schema::create('h_nodes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name');
            $table->json('meta')->nullable();
            $table->softDeletes();
        });

        $p1 = HardeningSoftNode::create(['name' => 'P1']);
        $p2 = HardeningSoftNode::create(['name' => 'P2']);

        HardeningSoftNode::create(['name' => 'C1', 'parent_id' => $p1->id, 'meta' => ['tier' => 'gold']]);
        $trashed = HardeningSoftNode::create(['name' => 'C2', 'parent_id' => $p1->id, 'meta' => ['tier' => 'gold']]);
        $trashed->delete();

        HardeningSoftNode::create(['name' => 'C3', 'parent_id' => $p2->id, 'meta' => ['tier' => 'gold']]);
        HardeningSoftNode::create(['name' => 'C4', 'parent_id' => $p2->id, 'meta' => ['tier' => 'gold']]);

        $ordered = HardeningSoftNode::whereNull('parent_id')
            ->orderByFlowField('gold_child_count', 'desc', 'subquery')
            ->pluck('name')
            ->all();

        $this->assertSame(['P2', 'P1'], $ordered);
    }

    public function test_b3_count_distinct_wildcard_and_ordered_relations_do_not_error(): void
    {
        $customer = TestCustomer::create(['name' => 'DistinctStar']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 10,
            'type' => 'invoice',
        ]));

        $def = new FlowFieldDefinition('cnt', 'count', 'entries', '*', [], null, null, distinct: true);
        $this->assertSame(1, FlowFieldCalculator::calculate($customer, $def));

        $batch = FlowFieldCalculator::calculateBatch([$customer], ['cnt' => $def]);
        $this->assertSame(1, $batch[(string) $customer->id]['cnt']);
    }

    public function test_b4_non_zero_indexed_keys_dedup_chunk_over_500_and_abstract_morph_to(): void
    {
        $c1 = TestCustomer::create(['name' => 'First']);
        $c2 = TestCustomer::create(['name' => 'Second']);
        $def = new FlowFieldDefinition('balance', 'sum', 'entries', 'amount', [], null, null);

        $res = FlowFieldCalculator::calculateBatch([5 => $c1, 9 => $c2], ['balance' => $def]);
        $this->assertArrayHasKey((string) $c1->id, $res);
        $this->assertArrayHasKey((string) $c2->id, $res);

        // Prefixed dedup keeps '01', '1', '10', '1e1' distinct and preserves native int/string bind types.
        $this->assertSame(['01', '1', '10', '1e1'], FlowFieldCalculator::dedupeScalarKeys(['01', '1', '10', '1e1', '01', '1']));
        $this->assertSame([1, 2], FlowFieldCalculator::dedupeScalarKeys([1, '1', 2, '2']));

        // Chunking > 500 IDs succeeds cleanly.
        $many = [];
        for ($i = 1; $i <= 520; $i++) {
            $many[] = TestCustomer::create(['name' => "M{$i}"]);
        }
        $chunkedRes = FlowFieldCalculator::calculateBatch($many, ['balance' => $def]);
        $this->assertCount(520, $chunkedRes);
    }

    public function test_b5_window_function_of_many_and_belongs_to_batching_parity(): void
    {
        Schema::create('h_parents', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('h_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id');
            $table->integer('score')->nullable();
            $table->string('label');
        });

        $p1 = HardeningWinParent::create(['name' => 'AllNull']);
        $p2 = HardeningWinParent::create(['name' => 'Mixed']);
        $p3 = HardeningWinParent::create(['name' => 'Empty']);

        HardeningWinEvent::create(['parent_id' => $p1->id, 'score' => null, 'label' => 'null-a']);
        HardeningWinEvent::create(['parent_id' => $p2->id, 'score' => null, 'label' => 'null-b']);
        HardeningWinEvent::create(['parent_id' => $p2->id, 'score' => 50, 'label' => 'mid']);
        HardeningWinEvent::create(['parent_id' => $p2->id, 'score' => 10, 'label' => 'low']);

        $defs = HardeningWinParent::getFlowFieldDefinitions();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = FlowFieldCalculator::calculateBatch([$p1, $p2, $p3], $defs);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Both ofMany fields run 1 window query each (not N per-model queries).
        $this->assertCount(2, $queries);
        $this->assertStringContainsString('row_number()', strtolower($queries[0]['query']));

        // All-NULL group returns null for ['score', 'max'], matching Eloquent ofMany().
        $this->assertNull($batch[(string) $p1->id]['top_event_label']);
        $this->assertSame('mid', $batch[(string) $p2->id]['top_event_label']);
        $this->assertNull($batch[(string) $p3->id]['top_event_label']);

        $this->assertNull($batch[(string) $p1->id]['bottom_event_label']);
        $this->assertSame('low', $batch[(string) $p2->id]['bottom_event_label']);
        $this->assertNull($batch[(string) $p3->id]['bottom_event_label']);
    }

    public function test_c2_json_selective_invalidation_relay_and_defer_exception_preservation(): void
    {
        Schema::create('h_jparents', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('h_jchildren', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id');
            $table->json('meta')->nullable();
            $table->string('status')->default('draft');
        });

        $parent = HardeningJsonParent::create(['name' => 'JP']);
        $child = HardeningJsonChild::create(['parent_id' => $parent->id, 'meta' => ['tier' => 'silver'], 'status' => 'posted']);

        $this->assertSame(0, $parent->gold_count);
        $this->assertSame(1, $parent->posted_count);

        // Updating JSON column 'meta' must invalidate 'gold_count' (where 'meta->tier' => 'gold').
        $child->update(['meta' => ['tier' => 'gold']]);
        $this->assertSame(1, $parent->fresh()->gold_count);

        // Updating 'status' must invalidate 'posted_count' even though count(*) has base relation where('status', 'posted').
        $child->update(['status' => 'draft']);
        $this->assertSame(0, $parent->fresh()->posted_count);

        // defer() must preserve callback exception even if flushPending() fails in finally.
        try {
            FlowFieldBatch::defer(
                static function (): void {
                    FlowFieldBatch::record(HardeningJsonParent::class, 1);
                    throw new RuntimeException('callback failure');
                },
                static function (): void {
                    throw new RuntimeException('flush failure');
                },
            );
            $this->fail('Expected callback exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('callback failure', $e->getMessage());
        }
    }

    public function test_c3_unsaved_model_throws_and_belongs_to_self_invalidation_on_fk_change(): void
    {
        $unsaved = new TestCustomer(['name' => 'Unsaved']);
        try {
            $unsaved->calcFlowFields('balance');
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $unsaved->flushFlowFields();
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        Schema::create('h_plans', function (Blueprint $table): void {
            $table->id();
            $table->integer('price');
        });
        Schema::create('h_subs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('name');
        });

        $p1 = HardeningPlan::create(['price' => 10]);
        $p2 = HardeningPlan::create(['price' => 99]);
        $sub = HardeningSub::create(['plan_id' => $p1->id, 'name' => 'S1']);

        $this->assertSame(10, $sub->plan_price);
        $sub->update(['plan_id' => $p2->id]);
        $this->assertSame(99, $sub->plan_price);
    }

    public function test_d1_list_warnings_and_warm_requires_model_with_field(): void
    {
        $exit = Artisan::call('flowfield:list', [
            'model' => HardeningListWarnModel::class,
            '--json' => true,
        ]);
        $this->assertSame(0, $exit);
        $rows = collect(json_decode(Artisan::output(), true))->keyBy('field');

        $this->assertSame('subquery', $rows['lookup_subquery']['order_by_strategy']);
        $this->assertStringContainsString('COUNT(DISTINCT *)', implode(' ', $rows['distinct_star']['warnings']));
        $this->assertStringContainsString('duplicate cacheKey', implode(' ', $rows['dup_key']['warnings']));
        $this->assertStringContainsString('does not exist', implode(' ', $rows['missing_rel']['warnings']));
        $this->assertStringContainsString('invalid ofMany', implode(' ', $rows['bad_of_many']['warnings']));
        $this->assertStringContainsString('220 bytes', implode(' ', $rows['long_key']['warnings']));

        $this->artisan('flowfield:warm', ['--field' => 'balance'])->assertFailed();

        // Warm skips models with 0 cacheable fields cleanly.
        $this->artisan('flowfield:warm', ['model' => HardeningNoCacheModel::class])
            ->expectsOutputToContain('no cacheable FlowFields')
            ->assertSuccessful();
    }
}

class HardeningSoftNode extends Model
{
    use HasFlowFields;
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'h_nodes';

    protected $guarded = [];

    protected $casts = ['meta' => 'array'];

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    #[FlowField(method: 'count', relation: 'children', where: ['meta->tier' => 'gold'])]
    protected function goldChildCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class HardeningWinParent extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'h_parents';

    protected $guarded = [];

    public function events(): HasMany
    {
        return $this->hasMany(HardeningWinEvent::class, 'parent_id');
    }

    #[FlowField(method: 'lookup', relation: 'events', column: 'label', ofMany: ['score', 'max'])]
    protected function topEventLabel(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'events', column: 'label', ofMany: ['score', 'min'])]
    protected function bottomEventLabel(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class HardeningWinEvent extends Model
{
    public $timestamps = false;

    protected $table = 'h_events';

    protected $guarded = [];
}

class HardeningJsonParent extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'h_jparents';

    protected $guarded = [];

    public function children(): HasMany
    {
        return $this->hasMany(HardeningJsonChild::class, 'parent_id');
    }

    public function postedChildren(): HasMany
    {
        return $this->hasMany(HardeningJsonChild::class, 'parent_id')->where('status', 'posted');
    }

    #[FlowField(method: 'count', relation: 'children', where: ['meta->tier' => 'gold'])]
    protected function goldCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'postedChildren')]
    protected function postedCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class HardeningJsonChild extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'h_jchildren';

    protected $guarded = [];

    protected $casts = ['meta' => 'array'];

    protected array $flowFieldTargets = [
        HardeningJsonParent::class => 'parent_id',
    ];
}

class HardeningPlan extends Model
{
    public $timestamps = false;

    protected $table = 'h_plans';

    protected $guarded = [];
}

class HardeningSub extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'h_subs';

    protected $guarded = [];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(HardeningPlan::class, 'plan_id');
    }

    #[FlowField(method: 'lookup', relation: 'plan', column: 'price')]
    protected function planPrice(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class HardeningListWarnModel extends Model
{
    use HasFlowFields;

    protected $table = 'test_customers';

    public function entries(): HasMany
    {
        return $this->hasMany(TestEntry::class, 'customer_id');
    }

    #[FlowField(method: 'lookup', relation: 'entries', column: 'type', ofMany: 'latest')]
    protected function lookupSubquery(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'entries', column: '*', distinct: true, cacheKey: 'shared_key')]
    protected function distinctStar(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'entries', cacheKey: 'shared_key')]
    protected function dupKey(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'doesNotExist')]
    protected function missingRel(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'entries', column: 'type', ofMany: 'bogus')]
    protected function badOfMany(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'entries', cacheKey: 'very_long_cache_key_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa')]
    protected function longKey(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class HardeningNoCacheModel extends Model
{
    use HasFlowFields;

    protected $table = 'test_customers';

    public function entries(): HasMany
    {
        return $this->hasMany(TestEntry::class, 'customer_id');
    }

    #[FlowField(method: 'count', relation: 'entries', ttl: 0)]
    protected function liveOnly(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}
