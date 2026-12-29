<?php

namespace Schtzie\FlowField\Tests\Integration;

use Aws\DynamoDb\DynamoDbClient;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\FlowFieldServiceProvider;
use Schtzie\FlowField\Support\FlowFieldCache;

class DynamoDbCacheTest extends Orchestra
{
    private string $endpoint;

    private string $region;

    private string $table;

    private string $key;

    private string $secret;

    private string $prefix;

    private bool $createdTable = false;

    private ?DynamoDbClient $client = null;

    protected function getPackageProviders($app): array
    {
        return [FlowFieldServiceProvider::class];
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

        if (getenv('FLOWFIELD_IT_DYNAMODB') !== '1') {
            $this->markTestSkipped('Set FLOWFIELD_IT_DYNAMODB=1 to run DynamoDB integration tests.');
        }

        if (! class_exists(DynamoDbClient::class)) {
            $this->markTestSkipped('aws/aws-sdk-php is required to run DynamoDB integration tests.');
        }

        $this->endpoint = getenv('FLOWFIELD_IT_DYNAMODB_ENDPOINT') ?: 'http://127.0.0.1:8000';
        $this->region = getenv('FLOWFIELD_IT_DYNAMODB_REGION') ?: 'us-east-1';
        $this->table = getenv('FLOWFIELD_IT_DYNAMODB_TABLE') ?: 'flowfield_it_cache';
        $this->key = getenv('FLOWFIELD_IT_DYNAMODB_KEY') ?: 'FLOWFIELDLOCAL';
        $this->secret = getenv('FLOWFIELD_IT_DYNAMODB_SECRET') ?: 'FLOWFIELDSECRET';
        $this->prefix = 'ff_it_dynamo_'.bin2hex(random_bytes(4));

        $this->client = new DynamoDbClient([
            'version' => 'latest',
            'region' => $this->region,
            'endpoint' => $this->endpoint,
            'credentials' => [
                'key' => $this->key,
                'secret' => $this->secret,
            ],
            'http' => [
                'connect_timeout' => 2,
                'timeout' => 5,
            ],
        ]);

        $this->ensureTable();

        config([
            'cache.stores.it_dynamodb' => [
                'driver' => 'dynamodb',
                'key' => $this->key,
                'secret' => $this->secret,
                'region' => $this->region,
                'endpoint' => $this->endpoint,
                'table' => $this->table,
                'prefix' => '',
            ],
            'flowfield.cache.store' => 'it_dynamodb',
            'flowfield.cache.prefix' => $this->prefix,
            'flowfield.cache.ttl' => 300,
            'flowfield.cache.batch_size' => 100,
            'flowfield.l1_cache' => false,
            'flowfield.fail_open' => false,
            'flowfield.auto_warm' => false,
        ]);

        FlowFieldCache::resetMemoizedState();
        $this->setUpSchema();
    }

    protected function tearDown(): void
    {
        FlowFieldCache::resetMemoizedState();

        if ($this->createdTable && $this->client !== null) {
            try {
                $this->client->deleteTable(['TableName' => $this->table]);
            } catch (\Throwable) {
                // Best-effort cleanup of test-created table only.
            }
        }

        parent::tearDown();
    }

    private function ensureTable(): void
    {
        assert($this->client !== null);
        $tables = $this->client->listTables()->get('TableNames') ?? [];

        if (is_array($tables) && in_array($this->table, $tables, true)) {
            return;
        }

        $this->client->createTable([
            'TableName' => $this->table,
            'AttributeDefinitions' => [
                ['AttributeName' => 'key', 'AttributeType' => 'S'],
            ],
            'KeySchema' => [
                ['AttributeName' => 'key', 'KeyType' => 'HASH'],
            ],
            'BillingMode' => 'PAY_PER_REQUEST',
        ]);
        $this->client->waitUntil('TableExists', ['TableName' => $this->table]);
        $this->createdTable = true;
    }

    private function setUpSchema(): void
    {
        Schema::dropIfExists('ff_dynamo_entries');
        Schema::dropIfExists('ff_dynamo_customers');

        Schema::create('ff_dynamo_customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('ff_dynamo_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->decimal('amount', 10, 2);
        });
    }

    public function test_warm_batch_125_models_crosses_batch_get_item_limit_and_custom_batch_size(): void
    {
        $customers = [];
        for ($i = 1; $i <= 125; $i++) {
            $c = DynamoItCustomer::create(['name' => "D{$i}"]);
            if ($i > 1) {
                DynamoItEntry::withoutEvents(fn () => DynamoItEntry::create([
                    'customer_id' => $c->id,
                    'amount' => $i * 10,
                ]));
            }
            $customers[] = $c;
        }

        FlowFieldCache::warmBatch($customers, ['balance', 'has_entries'], false);

        // Empty model round-trip: 0 and false must hit L2 with 0 SQL.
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

        // Invalidate exactly 5 models -> only those 5 IDs re-query SQL.
        $recomputeIds = array_map(fn (DynamoItCustomer $c) => $c->id, array_slice($customers, 10, 5));
        FlowFieldCache::invalidateMany(DynamoItCustomer::class, $recomputeIds);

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
        Cache::store('it_dynamodb')->put($canaryKey, 'alive', 300);

        config(['flowfield.cache.prefix' => "ff:it%{$tok}"]);
        FlowFieldCache::resetMemoizedState();

        $c1 = DynamoItCustomer::create(['name' => 'C1']);
        $c2 = DynamoItCustomer::create(['name' => 'C2']);
        $c3 = DynamoItCustomer::create(['name' => 'C3']);
        DynamoItEntry::withoutEvents(function () use ($c1, $c2, $c3): void {
            DynamoItEntry::create(['customer_id' => $c1->id, 'amount' => 100]);
            DynamoItEntry::create(['customer_id' => $c2->id, 'amount' => 200]);
            DynamoItEntry::create(['customer_id' => $c3->id, 'amount' => 300]);
        });

        FlowFieldCache::warmBatch([$c1, $c2, $c3], ['balance', 'entry_count'], false);
        $this->assertStringContainsString("ff%3Ait%25{$tok}", FlowFieldCache::buildKey($c1, 'balance'));

        // Single-field invalidate preserves sibling field.
        FlowFieldCache::invalidate(DynamoItCustomer::class, $c1->id, 'balance');
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertSame(1, FlowFieldCache::get($c1, 'entry_count'));

        // invalidateAll preserves sibling record.
        FlowFieldCache::invalidateAll(DynamoItCustomer::class, $c1->id);
        $this->assertNull(FlowFieldCache::get($c1, 'entry_count'));
        $this->assertEquals(200, (float) FlowFieldCache::get($c2, 'balance'));

        // invalidateMany deduplicates.
        FlowFieldCache::invalidateMany(DynamoItCustomer::class, [$c2->id, $c2->id, $c3->id]);
        $this->assertNull(FlowFieldCache::get($c2, 'balance'));
        $this->assertNull(FlowFieldCache::get($c3, 'balance'));

        // auto_warm: true updates cache after commit with 0 SQL on subsequent read.
        config(['flowfield.auto_warm' => true]);
        $this->assertEquals(100, (float) $c1->balance);
        DynamoItEntry::create(['customer_id' => $c1->id, 'amount' => 50]);
        $this->assertEquals(150, (float) FlowFieldCache::get($c1, 'balance'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertEquals(150, (float) $c1->balance);
        $readQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $readQueries);

        // Epoch flush rotates root epoch without calling DynamoDbStore::flush() and preserves canary.
        FlowFieldCache::flush();
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertSame('alive', Cache::store('it_dynamodb')->get($canaryKey));
        Cache::store('it_dynamodb')->forget($canaryKey);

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

    public function test_fail_open_handles_unreachable_dynamodb_endpoint(): void
    {
        $customer = DynamoItCustomer::create(['name' => 'Offline']);
        config([
            'cache.stores.it_dynamodb_broken' => [
                'driver' => 'dynamodb',
                'key' => 'FLOWFIELDLOCAL',
                'secret' => 'FLOWFIELDSECRET',
                'region' => 'us-east-1',
                'endpoint' => 'http://127.0.0.1:1',
                'table' => $this->table,
                'http' => [
                    'connect_timeout' => 0.3,
                    'timeout' => 0.5,
                ],
                'retries' => 0,
            ],
            'flowfield.cache.store' => 'it_dynamodb_broken',
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')->atLeast()->once();
        $this->assertEquals(0, (float) $customer->balance);
        FlowFieldCache::warmBatch([$customer], ['balance'], true);
        FlowFieldCache::flush();
    }
}

class DynamoItCustomer extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_customers';

    protected $guarded = [];

    public function entries(): HasMany
    {
        return $this->hasMany(DynamoItEntry::class, 'customer_id');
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

class DynamoItEntry extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_entries';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        DynamoItCustomer::class => 'customer_id',
    ];
}
