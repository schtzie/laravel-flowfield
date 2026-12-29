<?php

namespace Schtzie\FlowField\Tests\Integration;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Cache\MongoStore;
use MongoDB\Laravel\MongoDBServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\FlowFieldServiceProvider;
use Schtzie\FlowField\Support\FlowFieldCache;

class MongoDbCacheTest extends Orchestra
{
    private string $uri;

    private string $database;

    private string $collection;

    private string $prefix;

    private bool $isEphemeralCollection = false;

    protected function getPackageProviders($app): array
    {
        $providers = [FlowFieldServiceProvider::class];

        if (class_exists(MongoDBServiceProvider::class)) {
            $providers[] = MongoDBServiceProvider::class;
        }

        return $providers;
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('FLOWFIELD_IT_MONGODB') !== '1') {
            $this->markTestSkipped('Set FLOWFIELD_IT_MONGODB=1 to run MongoDB integration tests.');
        }

        if (! extension_loaded('mongodb')) {
            $this->markTestSkipped('ext-mongodb is required to run MongoDB integration tests.');
        }

        if (! class_exists(MongoStore::class)) {
            $this->markTestSkipped('mongodb/laravel-mongodb is required to run MongoDB integration tests.');
        }

        $this->uri = getenv('FLOWFIELD_IT_MONGODB_URI') ?: 'mongodb://127.0.0.1:27017';
        $this->database = getenv('FLOWFIELD_IT_MONGODB_DATABASE') ?: 'flowfield_it_test';
        $envCollection = getenv('FLOWFIELD_IT_MONGODB_COLLECTION');

        if (is_string($envCollection) && $envCollection !== '') {
            $this->collection = $envCollection;
            $this->isEphemeralCollection = false;
        } else {
            $this->collection = 'flowfield_it_cache_'.bin2hex(random_bytes(4));
            $this->isEphemeralCollection = true;
        }

        $this->prefix = 'ff_it_mongo_'.bin2hex(random_bytes(4));

        config([
            'database.connections.it_mongodb' => [
                'driver' => 'mongodb',
                'dsn' => $this->uri,
                'database' => $this->database,
            ],
            'cache.stores.it_mongodb' => [
                'driver' => 'mongodb',
                'connection' => 'it_mongodb',
                'collection' => $this->collection,
                'prefix' => '',
            ],
            'flowfield.cache.store' => 'it_mongodb',
            'flowfield.cache.prefix' => $this->prefix,
            'flowfield.cache.ttl' => 300,
            'flowfield.cache.batch_size' => 100,
            'flowfield.l1_cache' => false,
            'flowfield.fail_open' => false,
            'flowfield.auto_warm' => false,
        ]);

        $store = Cache::store('it_mongodb')->getStore();
        if (is_object($store) && method_exists($store, 'createTTLIndex')) {
            $store->createTTLIndex();
        }

        FlowFieldCache::resetMemoizedState();
        $this->setUpSchema();
    }

    protected function tearDown(): void
    {
        FlowFieldCache::resetMemoizedState();

        if ($this->isEphemeralCollection) {
            try {
                DB::connection('it_mongodb')->getMongoDB()->dropCollection($this->collection);
            } catch (\Throwable) {
                // Best-effort cleanup of ephemeral test collection only.
            }
        }

        parent::tearDown();
    }

    private function setUpSchema(): void
    {
        Schema::dropIfExists('ff_mongo_entries');
        Schema::dropIfExists('ff_mongo_customers');

        Schema::create('ff_mongo_customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('ff_mongo_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->decimal('amount', 10, 2);
        });
    }

    public function test_warm_batch_125_models_and_custom_batch_size(): void
    {
        $customers = [];
        for ($i = 1; $i <= 125; $i++) {
            $c = MongoItCustomer::create(['name' => "M{$i}"]);
            if ($i > 1) {
                MongoItEntry::withoutEvents(fn () => MongoItEntry::create([
                    'customer_id' => $c->id,
                    'amount' => $i * 10,
                ]));
            }
            $customers[] = $c;
        }

        FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], false);

        $this->assertNotNull(FlowFieldCache::get($customers[0], 'balance'));
        $this->assertEquals(0, (float) FlowFieldCache::get($customers[0], 'balance'));
        $this->assertFalse(FlowFieldCache::get($customers[0], 'has_entries'));

        foreach ([100, 25] as $batchSize) {
            config(['flowfield.cache.batch_size' => $batchSize]);

            DB::flushQueryLog();
            DB::enableQueryLog();
            FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], true);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertCount(0, $queries);
        }

        $recomputeIds = array_map(fn (MongoItCustomer $c) => $c->id, array_slice($customers, 10, 5));
        FlowFieldCache::invalidateMany(MongoItCustomer::class, $recomputeIds);

        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], true);
        $partialQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $partialQueries);
        $this->assertSame($recomputeIds, $partialQueries[0]['bindings']);
    }

    public function test_invalidation_epoch_flush_ttl_zero_prefix_and_auto_warm(): void
    {
        $tok = bin2hex(random_bytes(3));
        $canaryKey = "app:it_keep_{$tok}";
        Cache::store('it_mongodb')->put($canaryKey, 'alive', 300);

        config(['flowfield.cache.prefix' => "ff:it%{$tok}"]);
        FlowFieldCache::resetMemoizedState();

        $c1 = MongoItCustomer::create(['name' => 'C1']);
        $c2 = MongoItCustomer::create(['name' => 'C2']);
        $c3 = MongoItCustomer::create(['name' => 'C3']);
        MongoItEntry::withoutEvents(function () use ($c1, $c2, $c3): void {
            MongoItEntry::create(['customer_id' => $c1->id, 'amount' => 100]);
            MongoItEntry::create(['customer_id' => $c2->id, 'amount' => 200]);
            MongoItEntry::create(['customer_id' => $c3->id, 'amount' => 300]);
        });

        FlowFieldCache::warmBatch([$c1, $c2, $c3], ['balance', 'entry_count'], false);
        $this->assertStringContainsString("ff%3Ait%25{$tok}", FlowFieldCache::buildKey($c1, 'balance'));

        FlowFieldCache::invalidate(MongoItCustomer::class, $c1->id, 'balance');
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertSame(1, FlowFieldCache::get($c1, 'entry_count'));

        FlowFieldCache::invalidateAll(MongoItCustomer::class, $c1->id);
        $this->assertNull(FlowFieldCache::get($c1, 'entry_count'));
        $this->assertEquals(200, (float) FlowFieldCache::get($c2, 'balance'));

        FlowFieldCache::invalidateMany(MongoItCustomer::class, [$c2->id, $c2->id, $c3->id]);
        $this->assertNull(FlowFieldCache::get($c2, 'balance'));
        $this->assertNull(FlowFieldCache::get($c3, 'balance'));

        config(['flowfield.auto_warm' => true]);
        $this->assertEquals(100, (float) $c1->balance);
        MongoItEntry::create(['customer_id' => $c1->id, 'amount' => 50]);
        $this->assertEquals(150, (float) FlowFieldCache::get($c1, 'balance'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertEquals(150, (float) $c1->balance);
        $readQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $readQueries);

        FlowFieldCache::flush();
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertSame('alive', Cache::store('it_mongodb')->get($canaryKey));
        Cache::store('it_mongodb')->forget($canaryKey);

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

    public function test_fail_open_handles_unreachable_mongodb_endpoint(): void
    {
        $customer = MongoItCustomer::create(['name' => 'Offline']);
        config([
            'database.connections.it_mongodb_broken' => [
                'driver' => 'mongodb',
                'dsn' => 'mongodb://127.0.0.1:1/?serverSelectionTimeoutMS=300&connectTimeoutMS=300',
                'database' => $this->database,
            ],
            'cache.stores.it_mongodb_broken' => [
                'driver' => 'mongodb',
                'connection' => 'it_mongodb_broken',
                'collection' => $this->collection,
                'prefix' => '',
            ],
            'flowfield.cache.store' => 'it_mongodb_broken',
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')->atLeast()->once();
        $this->assertEquals(0, (float) $customer->balance);
        FlowFieldCache::warmBatch([$customer], ['balance'], true);
        FlowFieldCache::flush();
    }
}

class MongoItCustomer extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_customers';

    protected $guarded = [];

    public function entries(): HasMany
    {
        return $this->hasMany(MongoItEntry::class, 'customer_id');
    }

    #[FlowField(method: 'sum', relation: 'entries', column: 'amount')]
    protected function balance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'entries')]
    protected function entryCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'exists', relation: 'entries')]
    protected function hasEntries(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class MongoItEntry extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_entries';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        MongoItCustomer::class => 'customer_id',
    ];
}
