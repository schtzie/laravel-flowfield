<?php

namespace Schtzie\FlowField\Tests\Integration;

use Aws\DynamoDb\DynamoDbClient;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\FlowFieldServiceProvider;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Tests\Integration\Concerns\AssertsCacheLifecycle;
use Throwable;

class DynamoDbCacheTest extends Orchestra
{
    use AssertsCacheLifecycle;

    private static ?string $sharedTableName = null;

    private static bool $createdSharedTable = false;

    private string $endpoint;

    private string $region;

    private string $table;

    private string $key;

    private string $secret;

    private string $prefix;

    private string $itDriver = 'sqlite';

    private ?string $previousTimezone = null;

    /** @var array<string, class-string<Model>> */
    private array $previousMorphMap = [];

    private ?DynamoDbClient $client = null;

    private ?Store $spy = null;

    protected function getPackageProviders($app): array
    {
        return [FlowFieldServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $this->itDriver = $this->configureItDatabase($app);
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

        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->previousMorphMap = Relation::morphMap();
        Relation::morphMap(['dynamo_it_post' => DynamoItPost::class, 'dynamo_it_video' => DynamoItVideo::class], true);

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
            'cache.stores.it_dynamodb_prefixed' => [
                'driver' => 'dynamodb',
                'key' => $this->key,
                'secret' => $this->secret,
                'region' => $this->region,
                'endpoint' => $this->endpoint,
                'table' => $this->table,
                'prefix' => 'ff_store_pfx_',
            ],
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
            'flowfield.cache.store' => 'it_dynamodb',
            'flowfield.cache.prefix' => $this->prefix,
            'flowfield.cache.ttl' => 300,
            'flowfield.cache.batch_size' => 100,
            'flowfield.l1_cache' => false,
            'flowfield.fail_open' => false,
            'flowfield.auto_warm' => false,
        ]);

        $inner = Cache::store('it_dynamodb')->getStore();
        assert($inner instanceof DynamoDbStore);
        $this->spy = $this->registerDynamoDbCacheSpy($inner);

        FlowFieldCache::resetMemoizedState();
        $this->dropTables();
        $this->createTables();
    }

    protected function tearDown(): void
    {
        FlowFieldCache::resetMemoizedState();

        if ($this->client !== null) {
            try {
                $this->dropTables();
            } catch (Throwable) {
                // Best-effort SQL schema cleanup.
            }
        }

        if ($this->previousMorphMap !== [] || Relation::morphMap() !== []) {
            Relation::morphMap($this->previousMorphMap, false);
        }

        if ($this->previousTimezone !== null) {
            date_default_timezone_set($this->previousTimezone);
        }

        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$createdSharedTable && self::$sharedTableName !== null && class_exists(DynamoDbClient::class)) {
            try {
                $client = new DynamoDbClient([
                    'version' => 'latest',
                    'region' => getenv('FLOWFIELD_IT_DYNAMODB_REGION') ?: 'us-east-1',
                    'endpoint' => getenv('FLOWFIELD_IT_DYNAMODB_ENDPOINT') ?: 'http://127.0.0.1:8000',
                    'credentials' => [
                        'key' => getenv('FLOWFIELD_IT_DYNAMODB_KEY') ?: 'FLOWFIELDLOCAL',
                        'secret' => getenv('FLOWFIELD_IT_DYNAMODB_SECRET') ?: 'FLOWFIELDSECRET',
                    ],
                    'http' => [
                        'connect_timeout' => 2,
                        'timeout' => 5,
                    ],
                ]);
                $client->deleteTable(['TableName' => self::$sharedTableName]);
            } catch (Throwable) {
                // Best-effort cleanup of test-created table only.
            }
        }

        self::$createdSharedTable = false;
        self::$sharedTableName = null;

        parent::tearDownAfterClass();
    }

    protected function cacheStoreName(): string
    {
        return 'it_dynamodb';
    }

    protected function customerClass(): string
    {
        return DynamoItCustomer::class;
    }

    protected function createCustomer(string $name): Model
    {
        return DynamoItCustomer::create(['name' => $name]);
    }

    protected function createEntry(Model $customer, int|float $amount, bool $withEvents = true): Model
    {
        $callback = fn () => DynamoItEntry::create([
            'customer_id' => $customer->getKey(),
            'amount' => $amount,
        ]);

        return $withEvents ? $callback() : DynamoItEntry::withoutEvents($callback);
    }

    /**
     * Wrap DynamoDbStore in a subclass spy so FlowFieldCache keeps enforcing
     * DynamoDB's 25-item BatchWriteItem and 100-item BatchGetItem chunk limits.
     */
    private function registerDynamoDbCacheSpy(DynamoDbStore $inner, string $spyStoreName = 'it_spy'): DynamoDbStore
    {
        $spy = new class($inner, $this->table) extends DynamoDbStore
        {
            /** @var array<int, int> */
            public array $manyChunkSizes = [];

            public int $flushCalls = 0;

            private readonly DynamoDbStore $inner;

            public function __construct(DynamoDbStore $inner, string $table)
            {
                $this->inner = $inner;
                parent::__construct(
                    $inner->getClient(),
                    $table,
                    'key',
                    'value',
                    'expires_at',
                    $inner->getPrefix(),
                );
            }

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

            public function add($key, $value, $seconds)
            {
                return $this->inner->add($key, $value, $seconds);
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

            public function lock($name, $seconds = 0, $owner = null)
            {
                return $this->inner->lock($name, $seconds, $owner);
            }

            public function restoreLock($name, $owner)
            {
                return $this->inner->restoreLock($name, $owner);
            }

            public function refreshIfOwned($key, $expectedOwner, $seconds)
            {
                return method_exists($this->inner, 'refreshIfOwned')
                    ? $this->inner->refreshIfOwned($key, $expectedOwner, $seconds)
                    : false;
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

            public function setPrefix($prefix)
            {
                parent::setPrefix($prefix);
                $this->inner->setPrefix($prefix);
            }

            public function getClient()
            {
                return $this->inner->getClient();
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
        self::$createdSharedTable = true;
        self::$sharedTableName = $this->table;
    }

    private function dropTables(): void
    {
        Schema::dropIfExists('ff_dynamo_comments');
        Schema::dropIfExists('ff_dynamo_taggables');
        Schema::dropIfExists('ff_dynamo_tags');
        Schema::dropIfExists('ff_dynamo_videos');
        Schema::dropIfExists('ff_dynamo_posts');
        Schema::dropIfExists('ff_dynamo_order_lines');
        Schema::dropIfExists('ff_dynamo_orders');
        Schema::dropIfExists('ff_dynamo_entries');
        Schema::dropIfExists('ff_dynamo_customers');
    }

    private function createTables(): void
    {
        Schema::create('ff_dynamo_customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('ff_dynamo_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->decimal('amount', 10, 2);
        });
        Schema::create('ff_dynamo_orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id');
        });
        Schema::create('ff_dynamo_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('customer_id');
            $table->decimal('amount', 10, 2);
        });
        Schema::create('ff_dynamo_posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        Schema::create('ff_dynamo_videos', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        Schema::create('ff_dynamo_comments', function (Blueprint $table): void {
            $table->id();
            $table->string('commentable_type')->nullable();
            $table->unsignedBigInteger('commentable_id')->nullable();
            $table->string('body');
        });
        Schema::create('ff_dynamo_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('ff_dynamo_taggables', function (Blueprint $table): void {
            $table->unsignedBigInteger('tag_id');
            $table->string('taggable_type');
            $table->unsignedBigInteger('taggable_id');
        });
    }

    public function test_warm_batch_125_models_crosses_batch_get_item_limit_and_custom_batch_size(): void
    {
        assert($this->spy !== null);
        $this->assertWarmBatch125ModelsLifecycle('D', $this->spy);
    }

    public function test_invalidation_epoch_flush_ttl_zero_prefix_and_auto_warm(): void
    {
        assert($this->spy !== null);
        $this->assertInvalidationEpochFlushTtlZeroPrefixAndAutoWarm($this->spy, 'it_dynamodb_prefixed');
    }

    public function test_l1_parity_and_null_value_behavior(): void
    {
        assert($this->spy !== null);
        $this->assertL1ParityAndNullValueBehavior($this->spy);
    }

    public function test_transaction_rollback_and_after_commit(): void
    {
        $this->assertTransactionRollbackAndAfterCommit();
    }

    public function test_artisan_warm_missing_and_flush_commands(): void
    {
        assert($this->spy !== null);
        $this->assertArtisanWarmMissingAndFlushCommands($this->spy);
    }

    public function test_multihop_relay_defer_and_morph_pivot_lifecycle(): void
    {
        config(['flowfield.auto_warm' => true, 'flowfield.max_invalidation_depth' => 2]);

        $customer = DynamoItCustomer::create(['name' => 'RelayCustomer']);
        $order = DynamoItOrder::create(['customer_id' => $customer->id]);
        $this->assertEquals(0, (float) $customer->order_balance);

        FlowFieldBatch::defer(function () use ($order, $customer): void {
            DynamoItOrderLine::create(['order_id' => $order->id, 'customer_id' => $customer->id, 'amount' => 25]);
            DynamoItOrderLine::create(['order_id' => $order->id, 'customer_id' => $customer->id, 'amount' => 75]);
        });
        $this->assertEquals(100, (float) FlowFieldCache::get($customer, 'order_balance'));

        $post = DynamoItPost::create(['title' => 'Dynamo Post']);
        $video = DynamoItVideo::create(['title' => 'Dynamo Video']);
        $tag1 = DynamoItTag::create(['name' => 'T1']);
        $tag2 = DynamoItTag::create(['name' => 'T2']);

        // MorphMany + MorphOne + MorphTo (with morphMap) isolate Post and Video sharing the same ID.
        $this->assertSame(0, $post->comment_count);
        $this->assertSame(0, $video->comment_count);
        $this->assertNull($post->featured_comment_body);
        $comment = DynamoItComment::create([
            'commentable_type' => 'dynamo_it_post',
            'commentable_id' => $post->id,
            'body' => 'First',
        ]);
        $videoComment = DynamoItComment::create([
            'commentable_type' => 'dynamo_it_video',
            'commentable_id' => $video->id,
            'body' => 'ClipNote',
        ]);
        $orphanComment = DynamoItComment::create([
            'commentable_type' => null,
            'commentable_id' => null,
            'body' => 'Orphan',
        ]);
        $this->assertSame(1, $post->comment_count);
        $this->assertSame(1, $video->comment_count);
        $this->assertSame('First', $post->featured_comment_body);
        $this->assertSame('ClipNote', $video->featured_comment_body);

        FlowFieldCache::warmBatch([$comment, $videoComment, $orphanComment], ['commentable_title'], false);
        $this->assertSame('Dynamo Post', FlowFieldCache::get($comment, 'commentable_title'));
        $this->assertSame('Dynamo Video', FlowFieldCache::get($videoComment, 'commentable_title'));
        $this->assertNull($orphanComment->commentable_title);

        $comment->commentable()->associate($video);
        $comment->save();
        $this->assertSame(0, $post->comment_count);
        $this->assertSame(2, $video->comment_count);

        $comment->commentable()->dissociate();
        $comment->save();
        $this->assertSame(1, $video->comment_count);
        $comment->flushFlowFields('commentable_title');
        $this->assertNull($comment->commentable_title);

        $comment->delete();
        $videoComment->delete();
        $this->assertSame(0, $post->comment_count);
        $this->assertSame(0, $video->comment_count);

        $this->assertSame(0, $post->tag_count);
        $this->assertSame(0, $tag1->post_count);
        $this->assertSame(0, $tag2->post_count);

        $post->tags()->attach($tag1->id);
        $this->assertSame(1, $post->tag_count);
        $this->assertSame(1, $tag1->post_count);

        $post->tags()->sync([$tag2->id]);
        $this->assertSame(1, $post->tag_count);
        $this->assertSame(0, $tag1->post_count);
        $this->assertSame(1, $tag2->post_count);

        $post->tags()->detach($tag2->id);
        $this->assertSame(0, $post->tag_count);
        $this->assertSame(0, $tag2->post_count);
    }

    public function test_dynamodb_raw_expires_at_on_value_and_epoch_keys(): void
    {
        assert($this->client !== null);
        $store = Cache::store('it_dynamodb')->getStore();
        $storePrefix = $store->getPrefix();

        $customer = DynamoItCustomer::create(['name' => 'TtlInspect']);
        DynamoItEntry::withoutEvents(fn () => DynamoItEntry::create([
            'customer_id' => $customer->id,
            'amount' => 42,
        ]));

        $before = time();
        $this->assertEquals(42, (float) $customer->balance);
        $after = time();

        $valueKey = FlowFieldCache::buildKey($customer, 'balance');
        $encodedPrefix = str_replace(['%', ':'], ['%25', '%3A'], $this->prefix);
        $rootEpochKey = "{$encodedPrefix}:__epoch__:root";

        $valueItem = $this->client->getItem([
            'TableName' => $this->table,
            'Key' => ['key' => ['S' => $storePrefix.$valueKey]],
            'ConsistentRead' => true,
        ])->get('Item');
        $this->assertIsArray($valueItem);
        $this->assertArrayHasKey('expires_at', $valueItem);
        $valueExpiresAt = (int) $valueItem['expires_at']['N'];
        $this->assertGreaterThanOrEqual($before + 298, $valueExpiresAt);
        $this->assertLessThanOrEqual($after + 302, $valueExpiresAt);

        $epochItem = $this->client->getItem([
            'TableName' => $this->table,
            'Key' => ['key' => ['S' => $storePrefix.$rootEpochKey]],
            'ConsistentRead' => true,
        ])->get('Item');
        $this->assertIsArray($epochItem);
        $this->assertArrayHasKey('expires_at', $epochItem);
        $epochExpiresAt = (int) $epochItem['expires_at']['N'];
        // Lower-bound assertion remains valid both with Laravel's forever() double-offset and if fixed upstream.
        $this->assertGreaterThanOrEqual($after + (4 * 365 * 86400), $epochExpiresAt);
    }

    public function test_fail_open_and_fail_closed_on_unreachable_dynamodb_endpoint(): void
    {
        $this->assertFailOpenAndFailClosed('it_dynamodb_broken');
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

    public function orderLines(): HasMany
    {
        return $this->hasMany(DynamoItOrderLine::class, 'customer_id');
    }

    #[FlowField(method: 'sum', relation: 'entries', column: 'amount')]
    protected function balance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'orderLines', column: 'amount')]
    protected function orderBalance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'entries')]
    protected function entryCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'avg', relation: 'entries', column: 'amount')]
    protected function avgAmount(): Attribute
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

class DynamoItOrder extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        DynamoItCustomer::class => 'customer_id',
    ];
}

class DynamoItOrderLine extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_order_lines';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        DynamoItOrder::class => 'order_id',
    ];
}

class DynamoItPost extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_posts';

    protected $guarded = [];

    public function comments(): MorphMany
    {
        return $this->morphMany(DynamoItComment::class, 'commentable');
    }

    public function featuredComment(): MorphOne
    {
        return $this->morphOne(DynamoItComment::class, 'commentable');
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(DynamoItTag::class, 'taggable', 'ff_dynamo_taggables', 'taggable_id', 'tag_id')
            ->using(DynamoItTaggablePivot::class);
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'featuredComment', column: 'body')]
    protected function featuredCommentBody(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'tags')]
    protected function tagCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class DynamoItVideo extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_videos';

    protected $guarded = [];

    public function comments(): MorphMany
    {
        return $this->morphMany(DynamoItComment::class, 'commentable');
    }

    public function featuredComment(): MorphOne
    {
        return $this->morphOne(DynamoItComment::class, 'commentable');
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'featuredComment', column: 'body')]
    protected function featuredCommentBody(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class DynamoItComment extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_comments';

    protected $guarded = [];

    protected array $morphFlowFieldTargets = ['commentable'];

    public function commentable(): MorphTo
    {
        return $this->morphTo();
    }

    #[FlowField(method: 'lookup', relation: 'commentable', column: 'title')]
    protected function commentableTitle(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class DynamoItTag extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_tags';

    protected $guarded = [];

    public function posts(): MorphToMany
    {
        return $this->morphedByMany(DynamoItPost::class, 'taggable', 'ff_dynamo_taggables', 'tag_id', 'taggable_id')
            ->using(DynamoItTaggablePivot::class);
    }

    #[FlowField(method: 'count', relation: 'posts')]
    protected function postCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class DynamoItTaggablePivot extends MorphPivot
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_dynamo_taggables';

    protected array $flowFieldTargets = [
        DynamoItTag::class => 'tag_id',
    ];

    protected array $morphFlowFieldTargets = ['taggable'];
}
