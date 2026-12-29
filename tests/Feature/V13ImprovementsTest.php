<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class V13ImprovementsTest extends TestCase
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

    public function test_flowfield_list_json_and_v2_warnings_without_throwing(): void
    {
        $exit = Artisan::call('flowfield:list', [
            'model' => V13WarnModel::class,
            '--json' => true,
        ]);

        $this->assertSame(0, $exit);
        $payload = json_decode(Artisan::output(), true);
        $this->assertIsArray($payload);

        $byField = collect($payload)->keyBy('field');
        $this->assertNotEmpty($byField['lookup_wildcard']['warnings']);
        $this->assertNotEmpty($byField['distinct_min']['warnings']);
        $this->assertNotEmpty($byField['sum_wildcard']['warnings']);
        $this->assertStringContainsString('v2.0 deprecation', $byField['lookup_wildcard']['warnings'][0]);
        $this->assertStringContainsString('v2.0 deprecation', $byField['distinct_min']['warnings'][0]);
        $this->assertStringContainsString('v2.0 deprecation', $byField['sum_wildcard']['warnings'][0]);

        $this->artisan('flowfield:list', ['model' => V13WarnModel::class])
            ->expectsOutputToContain('[v2.0 deprecation]')
            ->assertSuccessful();
    }

    public function test_model_paths_discovery_and_warm_chunk_validation(): void
    {
        $customer = TestCustomer::create(['name' => 'ModelPaths']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 60,
            'type' => 'invoice',
        ]));

        $tmpDir = sys_get_temp_dir().'/flowfield_paths_'.uniqid();
        mkdir($tmpDir, 0777, true);
        $className = 'CustomPathCustomer'.uniqid();
        $file = $tmpDir."/{$className}.php";

        file_put_contents(
            $file,
            "<?php\nnamespace CustomFlowModels;\nclass {$className} extends \\".TestCustomer::class." {}\n"
        );
        require_once $file;

        config([
            'flowfield.model_paths' => [
                'CustomFlowModels\\' => $tmpDir,
                'CustomFlowModels' => $tmpDir,
                'Missing\\' => $tmpDir.'/missing',
            ],
        ]);

        try {
            $exit = Artisan::call('flowfield:list', ['--json' => true]);
            $this->assertSame(0, $exit);
            $decoded = json_decode(Artisan::output(), true);
            $models = array_values(array_unique(array_column($decoded, 'model')));
            $this->assertSame(["CustomFlowModels\\{$className}"], $models);

            $this->artisan('flowfield:warm', [
                'model' => TestCustomer::class,
                '--chunk' => '0',
            ])->assertFailed();

            $this->artisan('flowfield:warm', [
                'model' => TestCustomer::class,
                '--chunk' => '1',
            ])->assertSuccessful();

            $this->assertEquals(60, (float) Cache::store('array')->get("flowfield:testing:test_customers:{$customer->id}:balance"));
        } finally {
            @unlink($file);
            @rmdir($tmpDir);
        }
    }

    public function test_warm_batch_only_missing_and_warm_command_missing_on_array_and_file_stores(): void
    {
        $fileDir = sys_get_temp_dir().'/flowfield_file_cache_'.uniqid();
        mkdir($fileDir, 0777, true);
        config(['cache.stores.ff_file_test' => ['driver' => 'file', 'path' => $fileDir]]);

        $c1 = TestCustomer::create(['name' => 'EmptyWarm']);
        $c2 = TestCustomer::create(['name' => 'Cold']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $c2->id,
            'amount' => 125,
            'type' => 'invoice',
        ]));

        try {
            foreach (['array', 'ff_file_test'] as $store) {
                config([
                    'flowfield.cache.store' => $store,
                    'flowfield.tag_based' => false,
                    'flowfield.l1_cache' => false,
                ]);
                FlowFieldCache::resetMemoizedState();
                Cache::store($store)->clear();

                // Warm c1 with falsy 0 / false values.
                FlowFieldCache::warmBatch([$c1], ['balance', 'has_entries']);
                $this->assertEquals(0, (float) FlowFieldCache::get($c1, 'balance'));
                $this->assertFalse(FlowFieldCache::get($c1, 'has_entries'));

                DB::flushQueryLog();
                DB::enableQueryLog();
                FlowFieldCache::warmBatch([$c1], ['balance', 'has_entries'], true);
                $queriesWarm = DB::getQueryLog();
                DB::disableQueryLog();
                $this->assertCount(0, $queriesWarm, "Expected 0 SQL queries for warm 0/false entries on {$store}.");

                // CLI --missing skips c1 and warms c2.
                $this->artisan('flowfield:warm', [
                    'model' => TestCustomer::class,
                    '--field' => 'balance',
                    '--missing' => true,
                ])->assertSuccessful();
                $this->assertEquals(125, (float) FlowFieldCache::get($c2, 'balance'));

                // Scope withFlowFieldsIfMissing() does not re-query fully warm models.
                DB::flushQueryLog();
                DB::enableQueryLog();
                TestCustomer::withFlowFieldsIfMissing('balance', 'has_entries')->whereKey($c1->id)->get();
                $scopeQueries = DB::getQueryLog();
                DB::disableQueryLog();
                $this->assertCount(1, $scopeQueries, "Expected only parent SELECT on {$store}.");
            }
        } finally {
            File::deleteDirectory($fileDir);
        }
    }

    public function test_read_many_fail_open_logs_once_and_skips_write_storm(): void
    {
        Cache::extend('v13_failing_batch', function () {
            $store = new class extends ArrayStore
            {
                public int $putCalls = 0;

                public function many(array $keys): array
                {
                    throw new RuntimeException('Batch read down');
                }

                public function put($key, $value, $seconds): bool
                {
                    $this->putCalls++;
                    throw new RuntimeException('Write down');
                }
            };

            return Cache::repository($store);
        });

        $c1 = TestCustomer::create(['name' => 'F1']);
        $c2 = TestCustomer::create(['name' => 'F2']);

        config([
            'cache.stores.v13_failing_batch' => ['driver' => 'v13_failing_batch'],
            'flowfield.cache.store' => 'v13_failing_batch',
            'flowfield.tag_based' => false,
            'flowfield.l1_cache' => false,
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')->once();
        FlowFieldCache::warmBatch([$c1, $c2], ['balance'], true);

        config(['flowfield.fail_open' => false]);
        $this->expectException(RuntimeException::class);
        FlowFieldCache::warmBatch([$c1, $c2], ['balance'], true);
    }

    public function test_batch_record_many_dedupes_and_auto_warm_uses_single_where_in_query(): void
    {
        $c1 = TestCustomer::create(['name' => 'B1']);
        $c2 = TestCustomer::create(['name' => 'B2']);
        $c3 = TestCustomer::create(['name' => 'B3']);

        foreach ([$c1, $c2, $c3] as $idx => $c) {
            TestEntry::withoutEvents(fn () => TestEntry::create([
                'customer_id' => $c->id,
                'amount' => ($idx + 1) * 100,
                'type' => 'invoice',
            ]));
        }

        $flushed = [];
        FlowFieldBatch::defer(function () use ($c1, $c2): void {
            FlowFieldBatch::recordMany(TestCustomer::class, [$c1->id, (string) $c1->id, null, $c2->id]);
            FlowFieldBatch::recordMany(\stdClass::class, [1, 2]);
        }, function (string $class, int|string $id) use (&$flushed): void {
            $flushed[] = "{$class}:{$id}";
        });

        $this->assertSame([
            TestCustomer::class.':'.$c1->id,
            TestCustomer::class.':'.$c2->id,
        ], $flushed);

        config(['flowfield.auto_warm' => true]);
        DB::flushQueryLog();
        DB::enableQueryLog();

        FlowFieldBatch::defer(function () use ($c1, $c2, $c3): void {
            FlowFieldBatch::recordMany(TestCustomer::class, [$c1->id, $c2->id, $c3->id]);
        });

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $parentLoads = array_filter($queries, fn (array $q): bool => str_contains(strtolower($q['query']), 'from "test_customers"') && str_contains(strtolower($q['query']), ' in ('));
        $this->assertCount(1, $parentLoads);
        $this->assertEquals(100, (float) FlowFieldCache::get($c1, 'balance'));
        $this->assertEquals(200, (float) FlowFieldCache::get($c2, 'balance'));
        $this->assertEquals(300, (float) FlowFieldCache::get($c3, 'balance'));
    }

    public function test_self_referencing_has_many_join_matches_subquery_asc_and_desc(): void
    {
        Schema::create('v13_nodes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name');
        });

        $root = V13Node::create(['name' => 'Root']);
        $mid = V13Node::create(['name' => 'Mid', 'parent_id' => $root->id]);
        V13Node::create(['name' => 'Leaf1', 'parent_id' => $root->id]);
        V13Node::create(['name' => 'Leaf2', 'parent_id' => $mid->id]);

        foreach (['asc', 'desc'] as $dir) {
            $sub = V13Node::orderByFlowField('child_count', $dir, 'subquery')->orderBy('id')->pluck('name')->all();
            $joinQuery = V13Node::orderByFlowField('child_count', $dir, 'join')->orderBy('id');
            $this->assertStringContainsString('left join', strtolower($joinQuery->toSql()));
            $this->assertSame($sub, $joinQuery->pluck('name')->all());
        }
    }

    public function test_belongs_to_and_morph_to_batching_with_morph_map_and_unresolved_rows(): void
    {
        Schema::create('v13_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('price');
        });
        Schema::create('v13_articles', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->integer('score');
        });
        Schema::create('v13_videos', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->integer('score');
        });
        Schema::create('v13_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('target_type')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
        });

        $p1 = V13Plan::create(['name' => 'Starter', 'price' => 20]);
        $p2 = V13Plan::create(['name' => 'Pro', 'price' => 80]);
        $a1 = V13Article::create(['title' => 'Art', 'score' => 10]);
        $v1 = V13Video::create(['title' => 'Vid', 'score' => 50]);

        $originalMap = Relation::morphMap();
        Relation::morphMap(['v13_art' => V13Article::class, 'v13_vid' => V13Video::class], true);

        try {
            $i1 = V13Item::create(['plan_id' => $p1->id, 'target_type' => 'v13_art', 'target_id' => $a1->id]);
            $i2 = V13Item::create(['plan_id' => $p1->id, 'target_type' => 'v13_art', 'target_id' => $a1->id]);
            $i3 = V13Item::create(['plan_id' => $p2->id, 'target_type' => 'v13_vid', 'target_id' => $v1->id]);
            $iNull = V13Item::create(['plan_id' => null, 'target_type' => null, 'target_id' => $a1->id]);
            $iEmpty = V13Item::create(['plan_id' => 99999, 'target_type' => '', 'target_id' => $a1->id]);

            $defs = V13Item::getFlowFieldDefinitions();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $batch = FlowFieldCalculator::calculateBatch([$i1, $i2, $i3, $iNull, $iEmpty], [
                'plan_price_sum' => $defs['plan_price_sum'],
                'has_plan' => $defs['has_plan'],
                'target_score_sum' => $defs['target_score_sum'],
                'has_target' => $defs['has_target'],
                'no_target' => $defs['no_target'],
            ]);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            // 1 BelongsTo grouped query + 2 MorphTo grouped queries (v13_art + v13_vid) = 3 total for 5 items.
            $this->assertCount(3, $queries);
            $this->assertEquals(20, $batch[(string) $i1->id]['plan_price_sum']);
            $this->assertEquals(80, $batch[(string) $i3->id]['plan_price_sum']);
            $this->assertEquals(0, $batch[(string) $iNull->id]['plan_price_sum']);
            $this->assertFalse($batch[(string) $iNull->id]['has_plan']);
            $this->assertEquals(0, $batch[(string) $iEmpty->id]['plan_price_sum']);

            $this->assertEquals(10, $batch[(string) $i1->id]['target_score_sum']);
            $this->assertEquals(50, $batch[(string) $i3->id]['target_score_sum']);
            $this->assertEquals(0, $batch[(string) $iNull->id]['target_score_sum']);
            $this->assertFalse($batch[(string) $iNull->id]['has_target']);
            $this->assertTrue($batch[(string) $iNull->id]['no_target']);
            $this->assertEquals(0, $batch[(string) $iEmpty->id]['target_score_sum']);
        } finally {
            Relation::morphMap($originalMap, false);
        }
    }

    public function test_multi_connection_batch_invalidation_and_auto_warm_isolation(): void
    {
        config([
            'database.connections.v13_secondary' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'flowfield.auto_warm' => true,
        ]);

        Schema::connection('v13_secondary')->create('v13_mc_parents', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::connection('v13_secondary')->create('v13_mc_children', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id');
            $table->integer('amount');
        });
        Schema::create('v13_mc_parents', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('v13_mc_children', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id');
            $table->integer('amount');
        });

        $primaryParent = V13McParent::create(['id' => 1, 'name' => 'Primary']);
        V13McChild::create(['parent_id' => $primaryParent->id, 'amount' => 10]);

        $secondaryParent = (new V13McParent)->setConnection('v13_secondary');
        $secondaryParent->id = 1;
        $secondaryParent->name = 'Secondary';
        $secondaryParent->save();

        $secondaryChild = (new V13McChild)->setConnection('v13_secondary');
        $secondaryChild->parent_id = 1;
        $secondaryChild->amount = 500;
        $secondaryChild->save();

        $this->assertEquals(10, (float) $primaryParent->child_sum);
        $this->assertEquals(500, (float) $secondaryParent->child_sum);

        FlowFieldBatch::defer(function (): void {
            $extra = (new V13McChild)->setConnection('v13_secondary');
            $extra->parent_id = 1;
            $extra->amount = 250;
            $extra->save();
        });

        $this->assertEquals(10, (float) FlowFieldCache::get($primaryParent, 'child_sum'));
        $this->assertEquals(750, (float) FlowFieldCache::get($secondaryParent, 'child_sum'));
    }

    public function test_morph_to_many_and_has_one_through_join_order_by_parity(): void
    {
        Schema::create('v13_articles', function (Blueprint $t): void {
            $t->id();
            $t->string('title');
            $t->integer('score');
        });
        Schema::create('v13_m_tags', fn (Blueprint $t) => [$t->id(), $t->integer('weight')]);
        Schema::create('v13_m_taggables', function (Blueprint $t): void {
            $t->unsignedBigInteger('tag_id');
            $t->string('taggable_type');
            $t->unsignedBigInteger('taggable_id');
        });

        $a1 = V13Article::create(['title' => 'Low', 'score' => 1]);
        $a2 = V13Article::create(['title' => 'High', 'score' => 2]);
        $a3 = V13Article::create(['title' => 'Zero', 'score' => 3]);
        $t1 = V13MTag::create(['weight' => 5]);
        $t2 = V13MTag::create(['weight' => 50]);

        $a1->tags()->attach($t1->id);
        $a2->tags()->attach($t2->id);
        $this->assertNotNull($a3->id);

        $sub = V13Article::orderByFlowField('tag_weight_sum', 'desc', 'subquery')->orderBy('id')->pluck('title')->all();
        $join = V13Article::orderByFlowField('tag_weight_sum', 'desc', 'join')->orderBy('id');
        $this->assertStringContainsString('left join', strtolower($join->toSql()));
        $this->assertSame($sub, $join->pluck('title')->all());

        $tagSub = V13MTag::orderByFlowField('article_count', 'desc', 'subquery')->orderBy('id')->pluck('id')->all();
        $tagJoin = V13MTag::orderByFlowField('article_count', 'desc', 'join')->orderBy('id');
        $this->assertStringContainsString('left join', strtolower($tagJoin->toSql()));
        $this->assertSame($tagSub, $tagJoin->pluck('id')->all());
    }
}

class V13WarnModel extends Model
{
    use HasFlowFields;

    protected $table = 'test_customers';

    public function entries(): HasMany
    {
        return $this->hasMany(TestEntry::class, 'customer_id');
    }

    #[FlowField(method: 'lookup', relation: 'entries', ofMany: 'latest')]
    protected function lookupWildcard(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'min', relation: 'entries', column: 'amount', distinct: true)]
    protected function distinctMin(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'entries')]
    protected function sumWildcard(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class V13Node extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'v13_nodes';

    protected $guarded = [];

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

class V13Plan extends Model
{
    public $timestamps = false;

    protected $table = 'v13_plans';

    protected $guarded = [];
}

class V13Article extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'v13_articles';

    protected $guarded = [];

    public function tags(): MorphToMany
    {
        return $this->morphToMany(V13MTag::class, 'taggable', 'v13_m_taggables', 'taggable_id', 'tag_id');
    }

    #[FlowField(method: 'sum', relation: 'tags', column: 'weight')]
    protected function tagWeightSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class V13Video extends Model
{
    public $timestamps = false;

    protected $table = 'v13_videos';

    protected $guarded = [];
}

class V13MTag extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'v13_m_tags';

    protected $guarded = [];

    public function articles(): BelongsToMany
    {
        return $this->morphedByMany(V13Article::class, 'taggable', 'v13_m_taggables', 'tag_id', 'taggable_id');
    }

    #[FlowField(method: 'count', relation: 'articles', column: 'v13_articles.id')]
    protected function articleCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class V13Item extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'v13_items';

    protected $guarded = [];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(V13Plan::class, 'plan_id');
    }

    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    #[FlowField(method: 'sum', relation: 'plan', column: 'price')]
    protected function planPriceSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'exists', relation: 'plan')]
    protected function hasPlan(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'target', column: 'score')]
    protected function targetScoreSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'exists', relation: 'target')]
    protected function hasTarget(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'doesnt_exist', relation: 'target')]
    protected function noTarget(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class V13McParent extends Model
{
    use HasFlowFields;

    public $timestamps = false;

    protected $table = 'v13_mc_parents';

    protected $guarded = [];

    public function children(): HasMany
    {
        return $this->hasMany(V13McChild::class, 'parent_id');
    }

    #[FlowField(method: 'sum', relation: 'children', column: 'amount')]
    protected function childSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class V13McChild extends Model
{
    use InvalidatesFlowFields;

    public $timestamps = false;

    protected $table = 'v13_mc_children';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        V13McParent::class => 'parent_id',
    ];
}
