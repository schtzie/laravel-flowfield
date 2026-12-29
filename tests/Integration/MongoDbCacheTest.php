<?php

namespace Schtzie\FlowField\Tests\Integration;

use DateTimeInterface;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Cache\MongoStore;
use MongoDB\Laravel\MongoDBServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\FlowFieldServiceProvider;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Tests\Integration\Concerns\AssertsCacheLifecycle;
use Throwable;

class MongoDbCacheTest extends Orchestra
{
    use AssertsCacheLifecycle;

    private string $uri;

    private string $database;

    private string $collection;

    private string $prefix;

    private string $itDriver = 'sqlite';

    private bool $isEphemeralCollection = false;

    private ?string $previousTimezone = null;

    /** @var array<string, class-string<Model>> */
    private array $previousMorphMap = [];

    private ?Store $spy = null;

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
        $this->itDriver = $this->configureItDatabase($app);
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

        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->previousMorphMap = Relation::morphMap();
        Relation::morphMap(['mongo_it_post' => MongoItPost::class, 'mongo_it_video' => MongoItVideo::class], true);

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
            'database.connections.it_mongodb_broken' => [
                'driver' => 'mongodb',
                'dsn' => 'mongodb://127.0.0.1:1/?serverSelectionTimeoutMS=300&connectTimeoutMS=300',
                'database' => $this->database,
            ],
            'cache.stores.it_mongodb' => [
                'driver' => 'mongodb',
                'connection' => 'it_mongodb',
                'collection' => $this->collection,
                'prefix' => '',
            ],
            'cache.stores.it_mongodb_prefixed' => [
                'driver' => 'mongodb',
                'connection' => 'it_mongodb',
                'collection' => $this->collection,
                'prefix' => 'ff_store_pfx_',
            ],
            'cache.stores.it_mongodb_broken' => [
                'driver' => 'mongodb',
                'connection' => 'it_mongodb_broken',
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

        // Must run on the unwrapped MongoStore BEFORE activating the spy decorator.
        $store = Cache::store('it_mongodb')->getStore();
        if (is_object($store) && method_exists($store, 'createTTLIndex')) {
            $store->createTTLIndex();
        }

        $this->spy = $this->registerCacheSpy($store);

        FlowFieldCache::resetMemoizedState();
        $this->dropTables();
        $this->createTables();
    }

    protected function tearDown(): void
    {
        FlowFieldCache::resetMemoizedState();

        try {
            $this->dropTables();
        } catch (Throwable) {
            // Best-effort SQL schema cleanup.
        }

        if ($this->isEphemeralCollection) {
            try {
                DB::connection('it_mongodb')->getMongoDB()->dropCollection($this->collection);
            } catch (Throwable) {
                // Best-effort cleanup of ephemeral test collection only.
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

    protected function cacheStoreName(): string
    {
        return 'it_mongodb';
    }

    protected function customerClass(): string
    {
        return MongoItCustomer::class;
    }

    protected function createCustomer(string $name): Model
    {
        return MongoItCustomer::create(['name' => $name]);
    }

    protected function createEntry(Model $customer, int|float $amount, bool $withEvents = true): Model
    {
        $callback = fn () => MongoItEntry::create([
            'customer_id' => $customer->getKey(),
            'amount' => $amount,
        ]);

        return $withEvents ? $callback() : MongoItEntry::withoutEvents($callback);
    }

    private function dropTables(): void
    {
        Schema::dropIfExists('ff_mongo_comments');
        Schema::dropIfExists('ff_mongo_taggables');
        Schema::dropIfExists('ff_mongo_tags');
        Schema::dropIfExists('ff_mongo_videos');
        Schema::dropIfExists('ff_mongo_posts');
        Schema::dropIfExists('ff_mongo_order_lines');
        Schema::dropIfExists('ff_mongo_orders');
        Schema::dropIfExists('ff_mongo_entries');
        Schema::dropIfExists('ff_mongo_customers');
    }

    private function createTables(): void
    {
        Schema::create('ff_mongo_customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('ff_mongo_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->decimal('amount', 10, 2);
        });
        Schema::create('ff_mongo_orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id');
        });
        Schema::create('ff_mongo_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('customer_id');
            $table->decimal('amount', 10, 2);
        });
        Schema::create('ff_mongo_posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        Schema::create('ff_mongo_videos', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        Schema::create('ff_mongo_comments', function (Blueprint $table): void {
            $table->id();
            $table->string('commentable_type')->nullable();
            $table->unsignedBigInteger('commentable_id')->nullable();
            $table->string('body');
        });
        Schema::create('ff_mongo_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('ff_mongo_taggables', function (Blueprint $table): void {
            $table->unsignedBigInteger('tag_id');
            $table->string('taggable_type');
            $table->unsignedBigInteger('taggable_id');
        });
    }

    public function test_warm_batch_125_models_and_custom_batch_size(): void
    {
        assert($this->spy !== null);
        $this->assertWarmBatch125ModelsLifecycle('M', $this->spy);
    }

    public function test_invalidation_epoch_flush_ttl_zero_prefix_and_auto_warm(): void
    {
        assert($this->spy !== null);
        $this->assertInvalidationEpochFlushTtlZeroPrefixAndAutoWarm($this->spy, 'it_mongodb_prefixed');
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

        $customer = MongoItCustomer::create(['name' => 'RelayCustomer']);
        $order = MongoItOrder::create(['customer_id' => $customer->id]);
        $this->assertEquals(0, (float) $customer->order_balance);

        FlowFieldBatch::defer(function () use ($order, $customer): void {
            MongoItOrderLine::create(['order_id' => $order->id, 'customer_id' => $customer->id, 'amount' => 25]);
            MongoItOrderLine::create(['order_id' => $order->id, 'customer_id' => $customer->id, 'amount' => 75]);
        });
        $this->assertEquals(100, (float) FlowFieldCache::get($customer, 'order_balance'));

        $post = MongoItPost::create(['title' => 'Mongo Post']);
        $video = MongoItVideo::create(['title' => 'Mongo Video']);
        $tag1 = MongoItTag::create(['name' => 'T1']);
        $tag2 = MongoItTag::create(['name' => 'T2']);

        // MorphMany + MorphOne + MorphTo (with morphMap) isolate Post and Video sharing the same ID.
        $this->assertSame(0, $post->comment_count);
        $this->assertSame(0, $video->comment_count);
        $this->assertNull($post->featured_comment_body);
        $comment = MongoItComment::create([
            'commentable_type' => 'mongo_it_post',
            'commentable_id' => $post->id,
            'body' => 'First',
        ]);
        $videoComment = MongoItComment::create([
            'commentable_type' => 'mongo_it_video',
            'commentable_id' => $video->id,
            'body' => 'ClipNote',
        ]);
        $orphanComment = MongoItComment::create([
            'commentable_type' => null,
            'commentable_id' => null,
            'body' => 'Orphan',
        ]);
        $this->assertSame(1, $post->comment_count);
        $this->assertSame(1, $video->comment_count);
        $this->assertSame('First', $post->featured_comment_body);
        $this->assertSame('ClipNote', $video->featured_comment_body);

        FlowFieldCache::warmBatch([$comment, $videoComment, $orphanComment], ['commentable_title'], false);
        $this->assertSame('Mongo Post', FlowFieldCache::get($comment, 'commentable_title'));
        $this->assertSame('Mongo Video', FlowFieldCache::get($videoComment, 'commentable_title'));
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

    public function test_mongodb_ttl_index_and_raw_expiry_document(): void
    {
        $collection = DB::connection('it_mongodb')->getMongoDB()->selectCollection($this->collection);
        $ttlField = null;

        foreach ($collection->listIndexes() as $index) {
            if (isset($index['expireAfterSeconds']) && $index['expireAfterSeconds'] === 0) {
                $keys = $index->getKey();
                $ttlField = is_array($keys) ? array_key_first($keys) : null;

                break;
            }
        }

        $this->assertNotNull($ttlField, 'Expected MongoStore::createTTLIndex() to create an expireAfterSeconds=0 index.');

        $customer = MongoItCustomer::create(['name' => 'TtlInspect']);
        MongoItEntry::withoutEvents(fn () => MongoItEntry::create([
            'customer_id' => $customer->id,
            'amount' => 42,
        ]));

        $before = time();
        $this->assertEquals(42, (float) $customer->balance);
        $after = time();

        $storePrefix = Cache::store('it_mongodb')->getStore()->getPrefix();
        $valueKey = FlowFieldCache::buildKey($customer, 'balance');
        $encodedPrefix = str_replace(['%', ':'], ['%25', '%3A'], $this->prefix);
        $rootEpochKey = "{$encodedPrefix}:__epoch__:root";

        $valueDoc = $collection->findOne(['_id' => $storePrefix.$valueKey]);
        $this->assertNotNull($valueDoc);
        $rawValueExpiry = $this->normalizeMongoExpiry($valueDoc[$ttlField] ?? null);
        $this->assertNotNull($rawValueExpiry);
        $this->assertGreaterThanOrEqual($before + 295, $rawValueExpiry);
        $this->assertLessThanOrEqual($after + 305, $rawValueExpiry);

        $epochDoc = $collection->findOne(['_id' => $storePrefix.$rootEpochKey]);
        $this->assertNotNull($epochDoc);
        $rawEpochExpiry = $this->normalizeMongoExpiry($epochDoc[$ttlField] ?? null);
        if ($rawEpochExpiry !== null) {
            $this->assertGreaterThan($after + 86400, $rawEpochExpiry);
        }
    }

    public function test_fail_open_and_fail_closed_on_unreachable_mongodb_endpoint(): void
    {
        $this->assertFailOpenAndFailClosed('it_mongodb_broken');
    }

    private function normalizeMongoExpiry(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (is_object($value) && method_exists($value, 'toDateTime')) {
            return $value->toDateTime()->getTimestamp();
        }

        return is_numeric($value) ? (int) $value : null;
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

    public function orderLines(): HasMany
    {
        return $this->hasMany(MongoItOrderLine::class, 'customer_id');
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

class MongoItOrder extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        MongoItCustomer::class => 'customer_id',
    ];
}

class MongoItOrderLine extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_order_lines';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        MongoItOrder::class => 'order_id',
    ];
}

class MongoItPost extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_posts';

    protected $guarded = [];

    public function comments(): MorphMany
    {
        return $this->morphMany(MongoItComment::class, 'commentable');
    }

    public function featuredComment(): MorphOne
    {
        return $this->morphOne(MongoItComment::class, 'commentable');
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(MongoItTag::class, 'taggable', 'ff_mongo_taggables', 'taggable_id', 'tag_id')
            ->using(MongoItTaggablePivot::class);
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

class MongoItVideo extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_videos';

    protected $guarded = [];

    public function comments(): MorphMany
    {
        return $this->morphMany(MongoItComment::class, 'commentable');
    }

    public function featuredComment(): MorphOne
    {
        return $this->morphOne(MongoItComment::class, 'commentable');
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

class MongoItComment extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_comments';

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

class MongoItTag extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_tags';

    protected $guarded = [];

    public function posts(): MorphToMany
    {
        return $this->morphedByMany(MongoItPost::class, 'taggable', 'ff_mongo_taggables', 'tag_id', 'taggable_id')
            ->using(MongoItTaggablePivot::class);
    }

    #[FlowField(method: 'count', relation: 'posts')]
    protected function postCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class MongoItTaggablePivot extends MorphPivot
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_mongo_taggables';

    protected array $flowFieldTargets = [
        MongoItTag::class => 'tag_id',
    ];

    protected array $morphFlowFieldTargets = ['taggable'];
}
