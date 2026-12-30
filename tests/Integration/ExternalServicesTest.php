<?php

namespace Schtzie\FlowField\Tests\Integration;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\FlowFieldServiceProvider;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Throwable;

class ExternalServicesTest extends Orchestra
{
    private string $itDriver = '';

    /** @var array<string, class-string<Model>> */
    private array $previousMorphMap = [];

    protected function getPackageProviders($app): array
    {
        return [FlowFieldServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $driver = strtolower((string) getenv('FLOWFIELD_IT_DB_DRIVER'));
        $this->itDriver = $driver;

        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        $isMysqlFamily = in_array($driver, ['mysql', 'mariadb'], true);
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

        $redisHost = (string) (getenv('FLOWFIELD_IT_REDIS_HOST') ?: '127.0.0.1');
        $redisPort = (int) (getenv('FLOWFIELD_IT_REDIS_PORT') ?: 6379);
        $redisDb = (int) (getenv('FLOWFIELD_IT_REDIS_DB') ?: 15);
        $redisPassword = getenv('FLOWFIELD_IT_REDIS_PASSWORD');

        $app['config']->set('database.redis', [
            'client' => 'phpredis',
            'default' => [
                'host' => $redisHost,
                'port' => $redisPort,
                'database' => $redisDb,
                'password' => ($redisPassword !== false && $redisPassword !== '') ? $redisPassword : null,
            ],
        ]);

        $app['config']->set('cache.default', 'it_redis');
        $app['config']->set('cache.stores.it_redis', [
            'driver' => 'redis',
            'connection' => 'default',
        ]);
        $app['config']->set('flowfield.cache.store', 'it_redis');
        $app['config']->set('flowfield.cache.prefix', 'ff_it');
        $app['config']->set('flowfield.cache.ttl', 300);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array($this->itDriver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->markTestSkipped('Set FLOWFIELD_IT_DB_DRIVER=mysql|mariadb|pgsql to run external service integration tests.');
        }

        FlowFieldCache::resetMemoizedState();
        $this->previousMorphMap = Relation::morphMap();
        Relation::morphMap(['it_post' => ItPost::class, 'it_video' => ItVideo::class], true);
        Redis::connection('default')->flushdb();

        $this->dropTables();
        $this->createTables();
    }

    protected function tearDown(): void
    {
        if (in_array($this->itDriver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->dropTables();
            Redis::connection('default')->flushdb();
        }

        FlowFieldCache::resetMemoizedState();
        Relation::morphMap($this->previousMorphMap, false);

        parent::tearDown();
    }

    private function createTables(): void
    {
        Schema::create('ff_it_orgs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('ff_it_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('ff_it_orgs');
            $table->string('name');
        });
        Schema::create('ff_it_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('ff_it_customers');
            $table->string('status')->default('open');
        });
        Schema::create('ff_it_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('ff_it_orders');
            $table->foreignId('customer_id')->constrained('ff_it_customers');
            $table->string('kind')->default('invoice');
            $table->decimal('amount', 12, 2)->default(0);
            $table->timestamp('posted_at')->nullable();
        });
        Schema::create('ff_it_tags', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('ff_it_customer_tag', function (Blueprint $table) {
            $table->foreignId('customer_id')->constrained('ff_it_customers');
            $table->foreignId('tag_id')->constrained('ff_it_tags');
            $table->integer('weight')->default(1);
        });
        Schema::create('ff_it_posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
        });
        Schema::create('ff_it_videos', function (Blueprint $table) {
            $table->id();
            $table->string('title');
        });
        Schema::create('ff_it_comments', function (Blueprint $table) {
            $table->id();
            $table->string('commentable_type')->nullable();
            $table->unsignedBigInteger('commentable_id')->nullable();
            $table->integer('length')->default(0);
        });
        Schema::create('ff_it_taggables', function (Blueprint $table) {
            $table->foreignId('tag_id')->constrained('ff_it_tags');
            $table->string('taggable_type');
            $table->unsignedBigInteger('taggable_id');
        });
    }

    private function dropTables(): void
    {
        foreach ([
            'ff_it_taggables',
            'ff_it_comments',
            'ff_it_videos',
            'ff_it_posts',
            'ff_it_customer_tag',
            'ff_it_tags',
            'ff_it_lines',
            'ff_it_orders',
            'ff_it_customers',
            'ff_it_orgs',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /**
     * @return array{0: ItCustomer, 1: ItCustomer, 2: ItOrder, 3: ItLine, 4: ItPost, 5: ItTag}
     */
    private function seedGraph(): array
    {
        $org = ItOrg::create(['name' => 'Org']);
        $c1 = ItCustomer::create(['org_id' => $org->id, 'name' => 'Alpha']);
        $c2 = ItCustomer::create(['org_id' => $org->id, 'name' => 'Beta']);
        $o1 = ItOrder::create(['customer_id' => $c1->id, 'status' => 'paid']);

        $l1 = ItLine::withoutEvents(fn () => ItLine::create([
            'order_id' => $o1->id, 'customer_id' => $c1->id, 'kind' => 'invoice', 'amount' => 100, 'posted_at' => '2026-01-15 10:00:00',
        ]));
        ItLine::withoutEvents(fn () => ItLine::create([
            'order_id' => $o1->id, 'customer_id' => $c1->id, 'kind' => 'invoice', 'amount' => 100, 'posted_at' => '2026-01-15 12:00:00',
        ]));
        ItLine::withoutEvents(fn () => ItLine::create([
            'order_id' => $o1->id, 'customer_id' => $c1->id, 'kind' => 'refund', 'amount' => 50, 'posted_at' => '2026-02-01 09:00:00',
        ]));

        $tag1 = ItTag::create(['name' => 'VIP']);
        $tag2 = ItTag::create(['name' => 'Wholesale']);
        $c1->tags()->attach([$tag1->id => ['weight' => 10], $tag2->id => ['weight' => 5]]);

        $post = ItPost::create(['title' => 'Hello']);
        $video = ItVideo::create(['title' => 'Clip']);
        ItComment::withoutEvents(fn () => ItComment::create(['commentable_type' => 'it_post', 'commentable_id' => $post->id, 'length' => 12]));
        ItComment::withoutEvents(fn () => ItComment::create(['commentable_type' => 'it_video', 'commentable_id' => $video->id, 'length' => 99]));

        return [$c1, $c2, $o1, $l1, $post, $tag1];
    }

    public function test_aggregates_filters_distinct_and_strict_group_by_batch(): void
    {
        [$c1, $c2, , , $post] = $this->seedGraph();

        $this->assertEquals(250, (float) $c1->balance);
        $this->assertSame(3, $c1->line_count);
        $this->assertEquals(round(250 / 3, 2), round((float) $c1->avg_amount, 2));
        $this->assertEquals(round(250 / 3, 2), round((float) $c1->average_amount, 2));
        $this->assertEquals(50, (float) $c1->min_amount);
        $this->assertEquals(100, (float) $c1->max_amount);
        $this->assertTrue($c1->has_lines);
        $this->assertFalse($c1->no_lines);
        $this->assertTrue($c2->no_lines);
        $this->assertEquals(150, (float) $c1->distinct_amount_sum);
        $this->assertEquals(75, (float) $c1->distinct_amount_avg);
        $this->assertSame(2, $c1->distinct_kind_count);
        $this->assertSame(2, $c1->invoice_count);
        $this->assertSame(1, $c1->outside_band_count);
        $this->assertEquals(200, (float) $c1->jan_day_total);
        $this->assertSame('refund', $c1->latest_kind);

        // Strict-mode GROUP BY batching across HasMany, BelongsToMany, HasManyThrough, and HasOneThrough.
        FlowFieldCache::flush();
        $customers = ItCustomer::withFlowFields('balance', 'tag_count', 'through_sum', 'first_through_amount')->get()->keyBy('id');

        $this->assertEquals(250, (float) $customers[$c1->id]->balance);
        $this->assertSame(2, $customers[$c1->id]->tag_count);
        $this->assertEquals(250, (float) $customers[$c1->id]->through_sum);
        $this->assertEquals(0, (float) $customers[$c2->id]->through_sum);
        $this->assertSame(1, $post->comment_count);
    }

    public function test_order_by_flow_field_subquery_join_and_through_fallback(): void
    {
        $this->seedGraph();

        config(['flowfield.order_by_strategy' => 'subquery']);
        $subSum = ItCustomer::orderByFlowField('balance', 'desc')->orderBy('id')->pluck('name')->all();
        $subDoesnt = ItCustomer::orderByFlowField('no_lines', 'desc')->orderBy('id')->pluck('name')->all();
        $subDistinct = ItCustomer::orderByFlowField('distinct_amount_sum', 'desc')->orderBy('id')->pluck('name')->all();
        $subTags = ItCustomer::orderByFlowField('tag_count', 'desc')->orderBy('id')->pluck('name')->all();
        $subThrough = ItCustomer::orderByFlowField('through_sum', 'desc')->orderBy('id')->pluck('name')->all();
        $subOneThrough = ItCustomer::orderByFlowField('first_through_amount', 'desc')->orderBy('id')->pluck('name')->all();
        $subPostTags = ItPost::orderByFlowField('tag_count', 'desc')->orderBy('id')->pluck('id')->all();
        $subTagPosts = ItTag::orderByFlowField('post_count', 'desc')->orderBy('id')->pluck('id')->all();

        config(['flowfield.order_by_strategy' => 'join']);
        $joinSum = ItCustomer::orderByFlowField('balance', 'desc')->orderBy('id')->pluck('name')->all();
        $joinDoesnt = ItCustomer::orderByFlowField('no_lines', 'desc')->orderBy('id')->pluck('name')->all();
        $joinDistinct = ItCustomer::orderByFlowField('distinct_amount_sum', 'desc')->orderBy('id')->pluck('name')->all();
        $joinTagsQuery = ItCustomer::orderByFlowField('tag_count', 'desc')->orderBy('id');
        $joinThroughQuery = ItCustomer::orderByFlowField('through_sum', 'desc')->orderBy('id');
        $joinOneThroughQuery = ItCustomer::orderByFlowField('first_through_amount', 'desc')->orderBy('id');
        $joinPostTagsQuery = ItPost::orderByFlowField('tag_count', 'desc')->orderBy('id');
        $joinTagPostsQuery = ItTag::orderByFlowField('post_count', 'desc')->orderBy('id');
        $lookupSorted = ItCustomer::orderByFlowField('latest_kind', 'desc')->orderBy('id')->pluck('name')->all();

        $this->assertSame(['Alpha', 'Beta'], $subSum);
        $this->assertSame($subSum, $joinSum);
        $this->assertSame(['Beta', 'Alpha'], $subDoesnt);
        $this->assertSame($subDoesnt, $joinDoesnt);
        $this->assertSame(['Alpha', 'Beta'], $subDistinct);
        $this->assertSame($subDistinct, $joinDistinct);
        $this->assertStringContainsString('left join', strtolower($joinTagsQuery->toSql()));
        $this->assertSame($subTags, $joinTagsQuery->pluck('name')->all());
        $this->assertStringContainsString('left join', strtolower($joinThroughQuery->toSql()));
        $this->assertSame($subThrough, $joinThroughQuery->pluck('name')->all());
        $this->assertStringContainsString('left join', strtolower($joinOneThroughQuery->toSql()));
        $this->assertSame($subOneThrough, $joinOneThroughQuery->pluck('name')->all());
        $this->assertStringContainsString('left join', strtolower($joinPostTagsQuery->toSql()));
        $this->assertSame($subPostTags, $joinPostTagsQuery->pluck('id')->all());
        $this->assertStringContainsString('left join', strtolower($joinTagPostsQuery->toSql()));
        $this->assertSame($subTagPosts, $joinTagPostsQuery->pluck('id')->all());
        $this->assertCount(2, $lookupSorted);

        // Chained 'join'+'join' and mixed 'join'+'subquery' sorting verify unique aliases across strict SQL engines.
        $chainedJoin = ItCustomer::query()
            ->orderByFlowField('balance', 'desc', 'join')
            ->orderByFlowField('line_count', 'asc', 'join')
            ->orderBy('id');
        $chainedJoinSql = strtolower($chainedJoin->toSql());
        $this->assertStringContainsString('__ff_agg', $chainedJoinSql);
        $this->assertStringContainsString('__ff_agg_2', $chainedJoinSql);
        $this->assertSame(['Alpha', 'Beta'], $chainedJoin->pluck('name')->all());

        $mixedSort = ItCustomer::query()
            ->orderByFlowField('balance', 'desc', 'join')
            ->orderByFlowField('invoice_count', 'asc', 'subquery')
            ->orderBy('id');
        $this->assertSame(['Alpha', 'Beta'], $mixedSort->pluck('name')->all());

        $this->expectException(InvalidArgumentException::class);
        ItCustomer::orderByFlowField('latest_kind', 'desc', 'join');
    }

    public function test_redis_tagged_invalidation_l1_off_and_global_zero_ttl(): void
    {
        [$c1, $c2] = $this->seedGraph();
        Cache::store('it_redis')->put('app:ci_keep', 'alive', 300);

        $this->assertEquals(250, (float) $c1->balance);
        $this->assertSame(3, $c1->line_count);
        $this->assertEquals(0, (float) $c2->balance);

        // Single-field invalidation preserves sibling field.
        FlowFieldCache::invalidate(ItCustomer::class, $c1->id, 'balance');
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertSame(3, FlowFieldCache::get($c1, 'line_count'));

        // Entity invalidation preserves sibling record.
        FlowFieldCache::invalidateAll(ItCustomer::class, $c1->id);
        $this->assertNull(FlowFieldCache::get($c1, 'line_count'));
        $this->assertEquals(0, (float) FlowFieldCache::get($c2, 'balance'));

        // Root-epoch flush preserves unrelated app Redis key.
        FlowFieldCache::flush();
        $this->assertNull(FlowFieldCache::get($c2, 'balance'));
        $this->assertSame('alive', Cache::store('it_redis')->get('app:ci_keep'));

        // l1_cache = false reads external Redis updates immediately.
        config(['flowfield.l1_cache' => false]);
        $this->assertEquals(250, (float) $c1->balance);
        FlowFieldCache::put($c1, 'balance', 777);
        $this->assertEquals(777, (float) $c1->balance);

        // Global cache.ttl = 0 bypasses Redis reads and writes.
        FlowFieldCache::flush();
        config(['flowfield.cache.ttl' => 0, 'flowfield.l1_cache' => true]);
        $this->assertEquals(250, (float) $c1->balance);
        $this->assertNull(FlowFieldCache::get($c1, 'balance'));

        // warmBatch(onlyMissing: true) on Redis preserves 0 and false hits with l1_cache = false.
        config(['flowfield.cache.ttl' => null, 'flowfield.l1_cache' => false]);
        FlowFieldCache::flush();
        FlowFieldCache::warmBatch([$c2], ['balance', 'has_lines']);
        $this->assertEquals(0, (float) FlowFieldCache::get($c2, 'balance'));
        $this->assertFalse(FlowFieldCache::get($c2, 'has_lines'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        FlowFieldCache::warmBatch([$c2], ['balance', 'has_lines'], true);
        $warmQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $warmQueries);

        // Missing sibling field on c1 is computed while already-warm c2 skips SQL.
        FlowFieldCache::warmBatch([$c1, $c2], ['balance', 'has_lines'], true);
        $this->assertEquals(250, (float) FlowFieldCache::get($c1, 'balance'));
        $this->assertTrue(FlowFieldCache::get($c1, 'has_lines'));

        // Unrelated app key survives and fail_open gracefully handles unreadable Redis store config.
        $this->assertSame('alive', Cache::store('it_redis')->get('app:ci_keep'));

        config([
            'cache.stores.it_redis_broken' => [
                'driver' => 'redis',
                'connection' => 'it_redis_broken_conn',
            ],
            'database.redis.it_redis_broken_conn' => [
                'host' => '127.0.0.1',
                'port' => 1,
                'database' => 15,
                'timeout' => 0.2,
                'read_timeout' => 0.2,
            ],
            'flowfield.cache.store' => 'it_redis_broken',
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();
        Log::shouldReceive('warning')->atLeast()->once();
        FlowFieldCache::warmBatch([$c1], ['balance'], true);

        config(['flowfield.fail_open' => false]);
        FlowFieldCache::resetMemoizedState();
        $this->expectException(Throwable::class);
        FlowFieldCache::get($c1, 'balance');
    }

    public function test_after_commit_rollback_multihop_and_morph_pivot_invalidation(): void
    {
        [$c1, , $o1, , $post, $tag] = $this->seedGraph();
        config(['flowfield.auto_warm' => true, 'flowfield.max_invalidation_depth' => 2]);

        $this->assertEquals(250, (float) $c1->balance);

        try {
            DB::transaction(function () use ($o1, $c1): void {
                ItLine::create(['order_id' => $o1->id, 'customer_id' => $c1->id, 'kind' => 'invoice', 'amount' => 500]);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // Expected rollback.
        }

        // Rolled-back write must leave warm Redis cache intact.
        $this->assertEquals(250, (float) FlowFieldCache::get($c1, 'balance'));

        // Batched multi-hop writes propagate through pure relay ItOrder and re-warm ItCustomer.
        FlowFieldBatch::defer(function () use ($o1, $c1): void {
            ItLine::create(['order_id' => $o1->id, 'customer_id' => $c1->id, 'kind' => 'invoice', 'amount' => 25]);
            ItLine::create(['order_id' => $o1->id, 'customer_id' => $c1->id, 'kind' => 'invoice', 'amount' => 75]);
        });
        $this->assertEquals(350, (float) FlowFieldCache::get($c1, 'balance'));

        // Custom MorphPivot attach/sync/detach invalidates Post and Tag cleanly.
        $tag2 = ItTag::create(['name' => 'Priority']);
        $this->assertSame(0, $post->tag_count);
        $this->assertSame(0, $tag->post_count);
        $this->assertSame(0, $tag2->post_count);

        $post->tags()->attach($tag->id);
        $this->assertSame(1, $post->tag_count);
        $this->assertSame(1, $tag->post_count);

        $post->tags()->sync([$tag2->id]);
        $this->assertSame(1, $post->tag_count);
        $this->assertSame(0, $tag->post_count);
        $this->assertSame(1, $tag2->post_count);

        $post->tags()->detach($tag2->id);
        $this->assertSame(0, $post->tag_count);
        $this->assertSame(0, $tag2->post_count);

        // MorphOne lookup isolates Post and Video sharing the same ID.
        $video = ItVideo::query()->firstOrFail();
        $this->assertSame(12, $post->featured_comment_length);

        // MorphTo batching (with morphMap + null owner) and associate/dissociate invalidation.
        $postComment = ItComment::query()->where('commentable_type', 'it_post')->firstOrFail();
        $videoComment = ItComment::query()->where('commentable_type', 'it_video')->firstOrFail();
        $orphanComment = ItComment::create(['commentable_type' => null, 'commentable_id' => null, 'length' => 5]);
        FlowFieldCache::warmBatch([$postComment, $videoComment, $orphanComment], ['commentable_title'], false);
        $this->assertSame('Hello', FlowFieldCache::get($postComment, 'commentable_title'));
        $this->assertSame('Clip', FlowFieldCache::get($videoComment, 'commentable_title'));
        $this->assertNull($orphanComment->commentable_title);

        $this->assertSame(1, $post->comment_count);
        $this->assertSame(1, $video->comment_count);

        $postComment->commentable()->associate($video);
        $postComment->save();
        $this->assertSame(0, $post->comment_count);
        $this->assertSame(2, $video->comment_count);

        $postComment->commentable()->dissociate();
        $postComment->save();
        $this->assertSame(1, $video->comment_count);
        $postComment->flushFlowFields('commentable_title');
        $this->assertNull($postComment->commentable_title);
    }
}

class ItOrg extends Model
{
    public $timestamps = false;

    protected $table = 'ff_it_orgs';

    protected $guarded = [];
}

class ItCustomer extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_it_customers';

    protected $guarded = [];

    public function lines(): HasMany
    {
        return $this->hasMany(ItLine::class, 'customer_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ItTag::class, 'ff_it_customer_tag', 'customer_id', 'tag_id')->withPivot('weight');
    }

    public function throughLines(): HasManyThrough
    {
        return $this->hasManyThrough(ItLine::class, ItOrder::class, 'customer_id', 'order_id');
    }

    public function firstThroughLine(): HasOneThrough
    {
        return $this->hasOneThrough(ItLine::class, ItOrder::class, 'customer_id', 'order_id');
    }

    #[FlowField(method: 'sum', relation: 'lines', column: 'amount')]
    protected function balance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'lines')]
    protected function lineCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'avg', relation: 'lines', column: 'amount')]
    protected function avgAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'average', relation: 'lines', column: 'amount')]
    protected function averageAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'min', relation: 'lines', column: 'amount')]
    protected function minAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'max', relation: 'lines', column: 'amount')]
    protected function maxAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'exists', relation: 'lines')]
    protected function hasLines(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'doesnt_exist', relation: 'lines')]
    protected function noLines(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'lines', column: 'amount', distinct: true)]
    protected function distinctAmountSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'avg', relation: 'lines', column: 'amount', distinct: true)]
    protected function distinctAmountAvg(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'lines', column: 'kind', distinct: true)]
    protected function distinctKindCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'lines', where: ['kind' => ['not_in', ['refund']]])]
    protected function invoiceCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'lines', where: ['amount' => ['not_between', 80, 120]])]
    protected function outsideBandCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'lines', column: 'amount', where: ['posted_at' => ['date', '2026-01-15']])]
    protected function janDayTotal(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'lines', column: 'kind', ofMany: 'latest')]
    protected function latestKind(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'tags')]
    protected function tagCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'throughLines', column: 'amount')]
    protected function throughSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'firstThroughLine', column: 'amount')]
    protected function firstThroughAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class ItOrder extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_it_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        ItCustomer::class => 'customer_id',
    ];
}

class ItLine extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_it_lines';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        ItOrder::class => 'order_id',
    ];
}

class ItPost extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_it_posts';

    protected $guarded = [];

    public function comments(): MorphMany
    {
        return $this->morphMany(ItComment::class, 'commentable');
    }

    public function featuredComment(): MorphOne
    {
        return $this->morphOne(ItComment::class, 'commentable');
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(ItTag::class, 'taggable', 'ff_it_taggables', 'taggable_id', 'tag_id')
            ->using(ItTaggablePivot::class);
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'featuredComment', column: 'length')]
    protected function featuredCommentLength(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'tags')]
    protected function tagCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class ItVideo extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_it_videos';

    protected $guarded = [];

    public function comments(): MorphMany
    {
        return $this->morphMany(ItComment::class, 'commentable');
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class ItComment extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_it_comments';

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

class ItTag extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'ff_it_tags';

    protected $guarded = [];

    public function posts(): MorphToMany
    {
        return $this->morphedByMany(ItPost::class, 'taggable', 'ff_it_taggables', 'tag_id', 'taggable_id')
            ->using(ItTaggablePivot::class);
    }

    #[FlowField(method: 'count', relation: 'posts')]
    protected function postCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class ItTaggablePivot extends MorphPivot
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'ff_it_taggables';

    protected array $flowFieldTargets = [
        ItTag::class => 'tag_id',
    ];

    protected array $morphFlowFieldTargets = ['taggable'];
}
