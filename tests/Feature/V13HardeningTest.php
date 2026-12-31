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
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
        $setEpoch = new ReflectionMethod(FlowFieldCache::class, 'setL1Epoch');
        $setEpoch->invoke(null, 'r1', 'e1', true);
        $setEpoch->invoke(null, 'r2', 'e2', true);
        $setEpoch->invoke(null, 'r3', 'e3', true);

        $ref = new ReflectionClass(FlowFieldCache::class);
        $roots = $ref->getProperty('l1RootEpochs')->getValue();
        $this->assertCount(2, $roots);
        $this->assertArrayNotHasKey('r1', $roots);

        $normalize = new ReflectionMethod(FlowFieldCache::class, 'normalizeEpochToken');
        $this->assertNull($normalize->invoke(null, 'bad:token'));
        $this->assertNull($normalize->invoke(null, "bad\r\ntoken"));
        $this->assertNull($normalize->invoke(null, "bad\x00token"));
        $this->assertNull($normalize->invoke(null, 'bad{token}'));
        $this->assertNull($normalize->invoke(null, str_repeat('a', 65)));
        $this->assertSame('egoodtoken', $normalize->invoke(null, 'egoodtoken'));
        $this->assertSame('e0123456789abcdef', $normalize->invoke(null, 'e0123456789abcdef'));

        $encode = new ReflectionMethod(FlowFieldCache::class, 'encodeSegment');
        $this->assertSame(
            'a%20b%09c%7Fd%3Ae%25f%7Bg%7D%28h%29%2Fi%5Cj%40k',
            $encode->invoke(null, "a b\tc\x7fd:e%f{g}(h)/i\\j@k"),
        );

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

    public function test_round1_cr_h4_malformed_epoch_ttl_fails_loud_under_fail_open(): void
    {
        config(['flowfield.fail_open' => true, 'flowfield.cache.epoch_ttl' => 'bad']);
        $customer = TestCustomer::create(['name' => 'FailLoud']);

        foreach ([
            fn () => FlowFieldCache::flush(),
            fn () => FlowFieldCache::invalidateAll(TestCustomer::class, $customer->id),
            fn () => FlowFieldCache::invalidateMany(TestCustomer::class, [$customer->id]),
            fn () => FlowFieldCache::put($customer, 'balance', 10),
            fn () => FlowFieldCache::warm($customer, ['balance']),
            fn () => FlowFieldCache::warmBatch([$customer], ['balance'], true),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException for malformed epoch_ttl under fail_open.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_round1_sec_m2_and_log_sanitization_and_flush_exception_log(): void
    {
        foreach (["amount\n", "orders.amount\n", "*\n", "amount\r\n", "amount\0"] as $bad) {
            try {
                FlowFieldCalculator::assertValidColumnIdentifier($bad);
                $this->fail('Expected InvalidArgumentException for column: '.json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // QueryException logging must redact SQL bindings/serialized values.
        $customer = TestCustomer::create(['name' => 'LogRedact']);
        Cache::extend('qe_failing', function () {
            $store = new class extends ArrayStore
            {
                public function many(array $keys): array
                {
                    throw new QueryException('sqlite', 'select * from cache where key = ?', ['SECRET_BINDING_VALUE'], new RuntimeException('db error'));
                }
            };

            return Cache::repository($store);
        });
        config([
            'cache.stores.qe_failing' => ['driver' => 'qe_failing'],
            'flowfield.cache.store' => 'qe_failing',
            'flowfield.fail_open' => true,
            'flowfield.l1_cache' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static function (string $message, array $context): bool {
                return str_contains($message, 'remember')
                    && ($context['exception_class'] ?? null) === QueryException::class
                    && ! str_contains((string) ($context['exception'] ?? ''), 'SECRET_BINDING_VALUE');
            });
        $this->assertEquals(0, (float) $customer->balance);

        // defer() logs flush exception before rethrowing callback exception.
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'batch flush failed'));
        try {
            FlowFieldBatch::defer(
                static function (): void {
                    FlowFieldBatch::record(TestCustomer::class, 1);
                    throw new RuntimeException('primary error');
                },
                static function (): void {
                    throw new RuntimeException('secondary flush error');
                },
            );
            $this->fail('Expected primary error.');
        } catch (RuntimeException $e) {
            $this->assertSame('primary error', $e->getMessage());
        }
    }

    public function test_round1_q1_same_relation_mixed_sort_explicit_select_and_trailing_space_alias(): void
    {
        $c1 = TestCustomer::create(['name' => 'Alpha']);
        $c2 = TestCustomer::create(['name' => 'Beta']);
        TestEntry::withoutEvents(function () use ($c1, $c2): void {
            TestEntry::create(['customer_id' => $c1->id, 'amount' => 100, 'type' => 'invoice']);
            TestEntry::create(['customer_id' => $c1->id, 'amount' => 50, 'type' => 'invoice']);
            TestEntry::create(['customer_id' => $c2->id, 'amount' => 200, 'type' => 'invoice']);
        });

        // Trailing-whitespace alias detection picks __ff_agg_2 in SQL generation.
        $trailingSpace = TestCustomer::query()
            ->select(['test_customers.id', 'test_customers.name'])
            ->leftJoin('test_entries as __ff_agg ', 'test_customers.id', '=', '__ff_agg.customer_id')
            ->orderByFlowField('total_invoiced', 'desc', 'join');
        $this->assertStringContainsString('__ff_agg_2', $trailingSpace->toSql());

        // Same-relation filtered chained joins + explicit non-wildcard select + existing join + mixed join/subquery.
        $sameRel = TestCustomer::query()
            ->select(['test_customers.id', 'test_customers.name'])
            ->leftJoin('test_entries as __ff_agg', 'test_customers.id', '=', '__ff_agg.customer_id')
            ->distinct()
            ->orderByFlowField('total_invoiced', 'desc', 'join')
            ->orderByFlowField('entry_count', 'asc', 'subquery');
        $this->assertStringContainsString('__ff_agg_2', $sameRel->toSql());
        $this->assertSame(['Beta', 'Alpha'], $sameRel->pluck('name')->all());
    }

    public function test_round1_q3_mid_chunk_read_failure_in_warm_batch_executes_zero_sql_and_zero_writes(): void
    {
        $state = (object) ['manyCalls' => 0, 'writes' => 0];
        Cache::extend('q3_mid_chunk', function () use ($state) {
            $store = new class($state) extends ArrayStore
            {
                public function __construct(private readonly object $state)
                {
                    parent::__construct();
                }

                public function many(array $keys): array
                {
                    $this->state->manyCalls++;
                    // Call 1 & 2 are epoch reads (150 keys / 100 = 2 chunks); call 3 is value chunk 1, call 4 throws.
                    if ($this->state->manyCalls === 4) {
                        throw new RuntimeException('Mid-chunk read outage');
                    }

                    return parent::many($keys);
                }

                public function put($key, $value, $seconds): bool
                {
                    $this->state->writes++;

                    return parent::put($key, $value, $seconds);
                }

                public function putMany(array $values, $seconds): bool
                {
                    $this->state->writes++;

                    return parent::putMany($values, $seconds);
                }

                public function forever($key, $value): bool
                {
                    $this->state->writes++;

                    return parent::forever($key, $value);
                }
            };

            return Cache::repository($store);
        });

        $customers = [];
        for ($i = 1; $i <= 150; $i++) {
            $customers[] = TestCustomer::create(['name' => "Q3_{$i}"]);
        }

        // Seed warm epochs so value multi-get executes >100 keys (2 value chunks).
        config([
            'cache.stores.q3_mid_chunk' => ['driver' => 'q3_mid_chunk'],
            'flowfield.cache.store' => 'q3_mid_chunk',
            'flowfield.cache.batch_size' => 100,
            'flowfield.l1_cache' => false,
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();
        FlowFieldCache::warmBatch($customers, ['balance'], false);

        $state->manyCalls = 0;
        $state->writes = 0;
        Log::shouldReceive('warning')->once();
        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch($customers, ['balance'], true);
        $sqlCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $sqlCount);
        $this->assertSame(0, $state->writes);
    }

    public function test_round1_q4_record_outside_defer_on_secondary_connection_auto_warms_isolated(): void
    {
        config([
            'database.connections.r1_sec' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'flowfield.auto_warm' => true,
        ]);

        foreach ([null, 'r1_sec'] as $conn) {
            Schema::connection($conn)->create('r1_mc_parents', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
            });
            Schema::connection($conn)->create('r1_mc_children', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('parent_id');
                $t->integer('amount');
            });
        }

        $primary = R1McParent::create(['id' => 1, 'name' => 'Primary']);
        R1McChild::withoutEvents(fn () => R1McChild::create(['parent_id' => 1, 'amount' => 10]));

        $sec = (new R1McParent)->setConnection('r1_sec');
        $sec->id = 1;
        $sec->name = 'Sec';
        $sec->save();
        $secChild = (new R1McChild)->setConnection('r1_sec');
        $secChild->parent_id = 1;
        $secChild->amount = 333;
        $secChild->saveQuietly();

        FlowFieldCache::put($primary, 'child_sum', 10);
        FlowFieldCache::put($sec, 'child_sum', 1);

        // Call FlowFieldBatch::record() directly OUTSIDE defer().
        FlowFieldBatch::record(R1McParent::class, 1, 'r1_sec', DB::connection('r1_sec'));

        $this->assertEquals(10, (float) FlowFieldCache::get($primary, 'child_sum'));
        $this->assertEquals(333, (float) FlowFieldCache::get($sec, 'child_sum'));
    }

    public function test_round1_q5_and_cr_m2_belongs_to_batch_latest_oldest_soft_deletes_ties_and_fallback(): void
    {
        Schema::create('r1_plans', function (Blueprint $t): void {
            $t->id();
            $t->integer('price');
        });
        Schema::create('r1_subs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('plan_id')->nullable();
            $t->string('name');
        });
        Schema::create('r1_parents', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
        });
        Schema::create('r1_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('parent_id');
            $t->integer('score')->nullable();
            $t->string('label');
            $t->softDeletes();
        });

        // BelongsTo lookup IN-clause batching query count.
        $pl1 = R1Plan::create(['price' => 25]);
        $pl2 = R1Plan::create(['price' => 90]);
        $s1 = R1Sub::create(['plan_id' => $pl1->id, 'name' => 'A']);
        $s2 = R1Sub::create(['plan_id' => $pl1->id, 'name' => 'B']);
        $s3 = R1Sub::create(['plan_id' => $pl2->id, 'name' => 'C']);
        $s4 = R1Sub::create(['plan_id' => null, 'name' => 'D']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $subBatch = FlowFieldCalculator::calculateBatch([$s1, $s2, $s3, $s4], R1Sub::getFlowFieldDefinitions());
        $subSqlCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1, $subSqlCount);
        $this->assertSame(25, $subBatch[(string) $s1->id]['plan_price']);
        $this->assertSame(25, $subBatch[(string) $s2->id]['plan_price']);
        $this->assertSame(90, $subBatch[(string) $s3->id]['plan_price']);
        $this->assertNull($subBatch[(string) $s4->id]['plan_price']);

        // Window ofMany: latest, oldest, duplicate score tie-breaking, SoftDeletes, and limit fallback shape.
        $p1 = R1Parent::create(['name' => 'P1']);
        $e1 = R1Event::create(['parent_id' => $p1->id, 'score' => 10, 'label' => 'tie-low-id']);
        $e2 = R1Event::create(['parent_id' => $p1->id, 'score' => 10, 'label' => 'tie-high-id']);
        $trashed = R1Event::create(['parent_id' => $p1->id, 'score' => 999, 'label' => 'deleted']);
        $trashed->delete();
        $this->assertNotNull($e1->id);
        $this->assertNotNull($e2->id);

        $defs = R1Parent::getFlowFieldDefinitions();
        $batch = FlowFieldCalculator::calculateBatch([$p1], $defs);
        $this->assertSame('tie-high-id', $batch[(string) $p1->id]['latest_label']);
        $this->assertSame('tie-low-id', $batch[(string) $p1->id]['oldest_label']);
        $this->assertSame('tie-high-id', $batch[(string) $p1->id]['max_score_label']);
        $this->assertSame('tie-low-id', $batch[(string) $p1->id]['min_score_label']);
        $this->assertSame('tie-high-id', $batch[(string) $p1->id]['limited_latest_label']);
    }

    public function test_round1_q8_cr_h1_sec_m1_morph_to_guards_and_enforce_morph_map(): void
    {
        Schema::create('r1_morphs', function (Blueprint $t): void {
            $t->id();
            $t->string('target_type')->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
        });
        Schema::create('r1_plans', function (Blueprint $t): void {
            $t->id();
            $t->integer('price');
        });

        $plan = R1Plan::create(['price' => 50]);
        $badAlias = R1MorphItem::create(['target_type' => 'legacy_removed_type', 'target_id' => 1]);
        $badClass = R1MorphItem::create(['target_type' => 'App\\Models\\DeletedModel', 'target_id' => 1]);
        $badIface = R1MorphItem::create(['target_type' => \Countable::class, 'target_id' => 1]);
        $badStd = R1MorphItem::create(['target_type' => \stdClass::class, 'target_id' => 1]);
        $badAbstract = R1MorphItem::create(['target_type' => R1AbstractModel::class, 'target_id' => 1]);
        $unmappedConcrete = R1MorphItem::create(['target_type' => R1Plan::class, 'target_id' => $plan->id]);

        $defs = R1MorphItem::getFlowFieldDefinitions();

        $originalMap = Relation::morphMap();
        $originalRequire = Relation::requiresMorphMap();

        try {
            Relation::requireMorphMap(true);
            Relation::morphMap(['test_customer' => TestCustomer::class], false);

            foreach ([$badAlias, $badClass, $badIface, $badStd, $badAbstract, $unmappedConcrete] as $item) {
                $this->assertSame(0, FlowFieldCalculator::calculate($item, $defs['target_price_sum']));
                $many = FlowFieldCalculator::calculateMany($item, $defs);
                $this->assertSame(0, $many['target_price_sum']);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $batch = FlowFieldCalculator::calculateBatch(
                [$badAlias, $badClass, $badIface, $badStd, $badAbstract, $unmappedConcrete],
                $defs,
            );
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertCount(0, $queries);
            foreach ([$badAlias, $badClass, $badIface, $badStd, $badAbstract, $unmappedConcrete] as $item) {
                $this->assertSame(0, $batch[(string) $item->id]['target_price_sum']);
            }
        } finally {
            Relation::requireMorphMap($originalRequire);
            Relation::morphMap($originalMap, false);
        }
    }

    public function test_round1_c2_cr_h2_cr_h5_relay_min_depth_base_where_sum_dotted_json_and_enum_id(): void
    {
        Schema::create('r1_orgs', fn (Blueprint $t) => [$t->id(), $t->string('name')]);
        Schema::create('r1_orders', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('org_id'), $t->string('note')->nullable()]);
        Schema::create('r1_lines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->integer('amount');
            $t->string('status')->default('draft');
            $t->json('meta')->nullable();
        });

        $org = R1Org::create(['name' => 'Org']);
        $order = R1Order::create(['org_id' => $org->id]);
        $line = R1Line::create(['order_id' => $order->id, 'amount' => 100, 'status' => 'posted', 'meta' => ['nested' => ['key' => 'v1']]]);

        $this->assertEquals(100, (float) $order->posted_sum);
        $this->assertSame(0, $order->nested_gold_count);
        $this->assertEquals(100, (float) $org->total_revenue);

        // CR-H2(a): updating 'status' invalidates sum('amount') on relation with base where('status', 'posted').
        $line->update(['status' => 'draft']);
        $this->assertEquals(0, (float) $order->fresh()->posted_sum);

        // CR-H2(b): dotted JSON path 'meta->nested.key' resolves to 'meta' (Laravel compiles '->nested.key' to literal key "nested.key").
        $line->update(['meta' => ['nested.key' => 'gold']]);
        $this->assertSame(1, $order->fresh()->nested_gold_count);

        // Pure-relay model propagation via FlowFieldBatch::record().
        FlowFieldCache::put($org, 'total_revenue', 999);
        Schema::create('r1_relay_orders', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('org_id')]);
        $relayOrder = R1RelayOrder::create(['org_id' => $org->id]);
        FlowFieldBatch::record(R1RelayOrder::class, $relayOrder->id);
        $this->assertNull(FlowFieldCache::get($org, 'total_revenue'));

        // CR-H5: min-depth re-walk in batch defer() (A -> B -> C -> D, max_invalidation_depth = 2).
        Schema::create('r1_dnodes', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('parent_id')->nullable(), $t->string('name')]);
        $d = R1DepthNode::create(['name' => 'D']);
        $c = R1DepthNode::create(['name' => 'C', 'parent_id' => $d->id]);
        $b = R1DepthNode::create(['name' => 'B', 'parent_id' => $c->id]);
        $a = R1DepthNode::create(['name' => 'A', 'parent_id' => $b->id]);

        config(['flowfield.max_invalidation_depth' => 2]);
        foreach ([$a, $b, $c, $d] as $n) {
            FlowFieldCache::put($n, 'child_count', 1);
        }

        FlowFieldBatch::defer(function () use ($a, $b): void {
            R1DepthNode::create(['name' => 'LeafA', 'parent_id' => $a->id]);
            R1DepthNode::create(['name' => 'LeafB', 'parent_id' => $b->id]);
        });

        $this->assertNull(FlowFieldCache::get($d, 'child_count'));

        // BackedEnum target ID normalization via reflection.
        $norm = new ReflectionMethod(R1Line::class, 'normalizeTargetId');
        $this->assertSame(7, $norm->invoke($line, R1SampleEnum::Seven));

        // MorphPivot fallback check.
        $pivot = (new R1MorphPivot)->setRawAttributes(['target_id' => 1]);
        $rp = new \ReflectionProperty(MorphPivot::class, 'morphClass');
        $rp->setValue($pivot, 'pivot_alias');
        $resolveAttr = new ReflectionMethod(R1MorphPivot::class, 'resolveMorphTypeAttribute');
        $this->assertSame('pivot_alias', $resolveAttr->invoke($pivot, 'target_type'));
    }

    public function test_round1_c3_cr_h3_morph_to_self_invalidation_and_flush_o1(): void
    {
        Schema::create('r1_plans', fn (Blueprint $t) => [$t->id(), $t->integer('price')]);
        Schema::create('r1_morphs', function (Blueprint $t): void {
            $t->id();
            $t->string('target_type')->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
        });

        $p1 = R1Plan::create(['price' => 11]);
        $p2 = R1Plan::create(['price' => 77]);
        $item = R1MorphItem::create(['target_type' => R1Plan::class, 'target_id' => $p1->id]);

        $this->assertEquals(11, $item->target_price_sum);

        // Updating morph type to invalid class must not fatal in updated listener (CR-H3).
        $item->update(['target_type' => 'legacy_invalid_type']);
        $this->assertEquals(0, $item->target_price_sum);

        // Routing through FlowFieldBatch::defer() works for local MorphTo self-invalidation.
        $item->update(['target_type' => R1Plan::class, 'target_id' => $p1->id]);
        $this->assertEquals(11, $item->target_price_sum);
        FlowFieldBatch::defer(fn () => $item->update(['target_id' => $p2->id]));
        $this->assertEquals(77, $item->target_price_sum);

        // No-arg flushFlowFields() rotates entity epoch in O(1).
        $epochKey = "flowfield:__epoch__:testing:r1_morphs:{$item->id}";
        $beforeEpoch = Cache::store('array')->get($epochKey);
        $item->flushFlowFields();
        $afterEpoch = Cache::store('array')->get($epochKey);
        $this->assertNotSame($beforeEpoch, $afterEpoch);
    }

    public function test_round2_local_relation_pointer_ttl_not_frozen_and_low_polish(): void
    {
        Schema::create('r1_plans', fn (Blueprint $t) => [$t->id(), $t->integer('price')]);
        Schema::create('r1_morphs', function (Blueprint $t): void {
            $t->id();
            $t->string('target_type')->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
        });

        $p1 = R1Plan::create(['price' => 10]);
        $p2 = R1Plan::create(['price' => 25]);
        $item = R1MorphItem::create(['target_type' => R1Plan::class, 'target_id' => $p1->id]);

        // Populate memoized local relation pointers while ttl=0.
        config(['flowfield.cache.ttl' => 0]);
        $item->update(['target_id' => $p2->id]);
        $this->assertEquals(25, $item->target_price_sum);

        // Switching ttl to null without resetting memoized state must still self-invalidate.
        config(['flowfield.cache.ttl' => null]);
        $this->assertEquals(25, $item->target_price_sum);
        $item->update(['target_id' => $p1->id]);
        $this->assertEquals(10, $item->target_price_sum);

        // rewriteColumnForAlias strips quotes per dot-separated segment.
        $rewrite = new ReflectionMethod($item, 'rewriteColumnForAlias');
        $this->assertSame('ff_alias.status', $rewrite->invoke($item, '`nodes`.`status`', 'nodes', 'ff_alias'));

        // defer() redacts QueryException messages to SQLSTATE-only.
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static function (string $message, array $context): bool {
                return str_contains($message, 'batch flush failed')
                    && ($context['exception_class'] ?? null) === QueryException::class
                    && str_contains((string) ($context['exception'] ?? ''), 'SQLSTATE')
                    && ! str_contains((string) ($context['exception'] ?? ''), 'SECRET_BATCH_VALUE');
            });
        try {
            FlowFieldBatch::defer(
                static function (): void {
                    FlowFieldBatch::record(R1MorphItem::class, 1);
                    throw new RuntimeException('primary error');
                },
                static function (): void {
                    throw new QueryException('sqlite', 'select ?', ['SECRET_BATCH_VALUE'], new RuntimeException('db error'));
                },
            );
            $this->fail('Expected primary error.');
        } catch (RuntimeException $e) {
            $this->assertSame('primary error', $e->getMessage());
        }
    }

    public function test_round1_q9_and_d1_list_edge_cases_and_discover_models_filter(): void
    {
        $this->artisan('flowfield:list', ['model' => 'App\\Models\\NoSuchModel'])->assertFailed();

        $tmpDir = sys_get_temp_dir().'/r1_discover_'.uniqid();
        mkdir($tmpDir, 0777, true);
        config(['flowfield.model_paths' => ['R1Disc\\' => $tmpDir]]);

        try {
            $this->artisan('flowfield:list')
                ->expectsOutput('No FlowField definitions found.')
                ->assertSuccessful();

            $exit = Artisan::call('flowfield:list', ['--json' => true]);
            $this->assertSame(0, $exit);
            $this->assertSame('[]', trim(Artisan::output()));

            // Non-.php file must be ignored.
            file_put_contents($tmpDir.'/Ignored.php.bak', "<?php\n");
            $exit = Artisan::call('flowfield:list', ['--json' => true]);
            $this->assertSame(0, $exit);
            $this->assertSame('[]', trim(Artisan::output()));
        } finally {
            File::deleteDirectory($tmpDir);
        }

        // Non-JSON table output renders array ofMany and non-empty where.
        $this->artisan('flowfield:list', ['model' => R1Parent::class])
            ->expectsOutputToContain('["score","max"]')
            ->assertSuccessful();
    }

    public function test_round1_a2_warm_batch_only_missing_race_skips_stale_write(): void
    {
        $state = (object) ['valueWrites' => 0];
        $customer = TestCustomer::create(['name' => 'BatchRace']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 88,
            'type' => 'invoice',
        ]));

        Cache::extend('wb_race_spy', function () use ($state) {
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

                    return false;
                }

                public function putMany(array $values, $seconds): bool
                {
                    foreach (array_keys($values) as $k) {
                        if (! str_contains((string) $k, ':__epoch__:')) {
                            $this->state->valueWrites++;
                        }
                    }

                    return parent::putMany($values, $seconds);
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
            'cache.stores.wb_race_spy' => ['driver' => 'wb_race_spy'],
            'flowfield.cache.store' => 'wb_race_spy',
            'flowfield.l1_cache' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        FlowFieldCache::warmBatch([$customer], ['balance'], true);
        $this->assertSame(0, $state->valueWrites);
    }

    public function test_irrelevant_update_skips_ancestor_propagation_and_preserves_relevant_through_ancestor(): void
    {
        Schema::create('r3_orgs', fn (Blueprint $t) => [$t->id(), $t->string('name')]);
        Schema::create('r3_orders', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('org_id')]);
        Schema::create('r3_lines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('status')->default('draft');
            $t->string('notes')->nullable();
        });

        $org = R3Org::create(['name' => 'Org']);
        $order = R3Order::create(['org_id' => $org->id]);
        $line = R3Line::create(['order_id' => $order->id, 'status' => 'draft', 'notes' => 'a']);

        // Warm both Org fields and Order field.
        $this->assertSame(1, $order->line_count);
        $this->assertSame(1, $org->order_count);
        $this->assertSame(0, $org->active_line_count);

        config(['flowfield.auto_warm' => true]);
        DB::enableQueryLog();
        DB::flushQueryLog();

        // Updating an untracked column ('notes') must NOT load Order/Org or auto-warm ancestors.
        $line->update(['notes' => 'irrelevant']);
        $queries = DB::getQueryLog();
        $this->assertCount(1, $queries, 'Expected only the UPDATE query for an irrelevant column change.');
        $this->assertSame(1, FlowFieldCache::get($order, 'line_count'));
        $this->assertSame(0, FlowFieldCache::get($org, 'active_line_count'));

        // Updating 'status' affects Org::active_line_count (via hasManyThrough) even though Order::line_count is unaffected.
        $line->update(['status' => 'active']);
        $this->assertSame(1, $org->fresh()->active_line_count);
    }

    public function test_batch_record_inside_defer_propagates_ancestors_in_single_where_in_query(): void
    {
        Schema::create('r3_orgs', fn (Blueprint $t) => [$t->id(), $t->string('name')]);
        Schema::create('r3_orders', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('org_id')]);

        $orgs = [];
        $orders = [];
        for ($i = 1; $i <= 5; $i++) {
            $orgs[$i] = R3Org::create(['name' => "Org {$i}"]);
            $orders[$i] = R3Order::create(['org_id' => $orgs[$i]->id]);
            FlowFieldCache::put($orgs[$i], 'order_count', 999);
        }

        config(['flowfield.auto_warm' => false]);
        DB::enableQueryLog();
        DB::flushQueryLog();

        FlowFieldBatch::defer(function () use ($orders): void {
            foreach ($orders as $order) {
                FlowFieldBatch::record(R3Order::class, $order->id);
            }
        });

        $selects = array_values(array_filter(
            DB::getQueryLog(),
            static fn (array $q): bool => str_starts_with(strtolower(ltrim($q['query'])), 'select'),
        ));

        $this->assertCount(1, $selects, 'Expected a single batched WHERE IN SELECT for ancestor propagation.');

        foreach ($orgs as $org) {
            $this->assertNull(FlowFieldCache::get($org, 'order_count'));
        }

        // Custom flusher receives propagated ancestors, and max_invalidation_depth=0 skips propagation.
        $flushed = [];
        FlowFieldBatch::defer(
            static function () use ($orders): void {
                FlowFieldBatch::record(R3Order::class, $orders[1]->id);
            },
            static function (string $class, int|string $id) use (&$flushed): void {
                $flushed[] = [$class, $id];
            },
        );
        $this->assertContains([R3Org::class, $orgs[1]->id], $flushed);

        $flushedDepth0 = [];
        config(['flowfield.max_invalidation_depth' => 0]);
        FlowFieldBatch::defer(
            static function () use ($orders): void {
                FlowFieldBatch::record(R3Order::class, $orders[1]->id);
            },
            static function (string $class, int|string $id) use (&$flushedDepth0): void {
                $flushedDepth0[] = [$class, $id];
            },
        );
        $this->assertSame([[R3Order::class, $orders[1]->id]], $flushedDepth0);

        // If expandPendingPropagation() throws (e.g. missing table), static state and custom flusher must be cleared.
        config(['flowfield.max_invalidation_depth' => 5]);
        Schema::dropIfExists('r3_orders');
        $staleFlusherCalled = false;
        $threw = false;
        try {
            FlowFieldBatch::defer(
                static function () use ($orders): void {
                    FlowFieldBatch::record(R3Order::class, $orders[1]->id);
                },
                static function () use (&$staleFlusherCalled): void {
                    $staleFlusherCalled = true;
                },
            );
        } catch (QueryException) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertFalse($staleFlusherCalled);

        $nextFlushed = [];
        FlowFieldBatch::defer(
            static function () use ($orgs): void {
                FlowFieldBatch::record(R3Org::class, $orgs[2]->id);
            },
            static function (string $class, int|string $id) use (&$nextFlushed): void {
                $nextFlushed[] = [$class, $id];
            },
        );
        $this->assertFalse($staleFlusherCalled);
        $this->assertSame([[R3Org::class, $orgs[2]->id]], $nextFlushed);
    }
}

enum R1SampleEnum: int
{
    case Seven = 7;
}

abstract class R1AbstractModel extends Model {}

class R1Plan extends Model
{
    public $timestamps = false;

    protected $table = 'r1_plans';

    protected $guarded = [];
}

class R1Sub extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'r1_subs';

    protected $guarded = [];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(R1Plan::class, 'plan_id');
    }

    #[FlowField(method: 'lookup', relation: 'plan', column: 'price')]
    protected function planPrice(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R1Parent extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'r1_parents';

    protected $guarded = [];

    public function events(): HasMany
    {
        return $this->hasMany(R1Event::class, 'parent_id');
    }

    public function limitedEvents(): HasMany
    {
        return $this->hasMany(R1Event::class, 'parent_id')->limit(10);
    }

    #[FlowField(method: 'lookup', relation: 'events', column: 'label', ofMany: 'latest')]
    protected function latestLabel(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'events', column: 'label', ofMany: 'oldest')]
    protected function oldestLabel(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'events', column: 'label', ofMany: ['score', 'max'], where: ['score' => ['>=', 0]])]
    protected function maxScoreLabel(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'events', column: 'label', ofMany: ['score', 'min'])]
    protected function minScoreLabel(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'limitedEvents', column: 'label', ofMany: 'latest')]
    protected function limitedLatestLabel(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R1Event extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'r1_events';

    protected $guarded = [];
}

class R1MorphItem extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'r1_morphs';

    protected $guarded = [];

    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    #[FlowField(method: 'sum', relation: 'target', column: 'price')]
    protected function targetPriceSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R1McParent extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'r1_mc_parents';

    protected $guarded = [];

    public function children(): HasMany
    {
        return $this->hasMany(R1McChild::class, 'parent_id');
    }

    #[FlowField(method: 'sum', relation: 'children', column: 'amount')]
    protected function childSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R1McChild extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'r1_mc_children';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        R1McParent::class => 'parent_id',
    ];
}

class R1Org extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'r1_orgs';

    protected $guarded = [];

    public function orders(): HasMany
    {
        return $this->hasMany(R1Order::class, 'org_id');
    }

    public function lines(): HasManyThrough
    {
        return $this->hasManyThrough(R1Line::class, R1Order::class, 'org_id', 'order_id');
    }

    #[FlowField(method: 'sum', relation: 'lines', column: 'amount')]
    protected function totalRevenue(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R1Order extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'r1_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        R1Org::class => 'org_id',
    ];

    public function postedLines(): HasMany
    {
        return $this->hasMany(R1Line::class, 'order_id')->where('status', 'posted');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(R1Line::class, 'order_id');
    }

    #[FlowField(method: 'sum', relation: 'postedLines', column: 'amount')]
    protected function postedSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'lines', where: ['meta->nested.key' => 'gold'])]
    protected function nestedGoldCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R1RelayOrder extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'r1_relay_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        R1Org::class => 'org_id',
    ];
}

class R1Line extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'r1_lines';

    protected $guarded = [];

    protected $casts = ['meta' => 'array'];

    protected array $flowFieldTargets = [
        R1Order::class => 'order_id',
    ];
}

class R1DepthNode extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'r1_dnodes';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        self::class => 'parent_id',
    ];

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    #[FlowField(method: 'count', relation: 'children')]
    protected function childCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R1MorphPivot extends MorphPivot
{
    use InvalidatesFlowFields;

    protected $morphType = 'target_type';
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

class R3Org extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'r3_orgs';

    protected $guarded = [];

    public function orders(): HasMany
    {
        return $this->hasMany(R3Order::class, 'org_id');
    }

    public function lines(): HasManyThrough
    {
        return $this->hasManyThrough(R3Line::class, R3Order::class, 'org_id', 'order_id');
    }

    #[FlowField(method: 'count', relation: 'orders')]
    protected function orderCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'lines', where: ['status' => 'active'])]
    protected function activeLineCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R3Order extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'r3_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        R3Org::class => 'org_id',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(R3Line::class, 'order_id');
    }

    #[FlowField(method: 'count', relation: 'lines')]
    protected function lineCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class R3Line extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'r3_lines';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        R3Order::class => 'order_id',
    ];
}
