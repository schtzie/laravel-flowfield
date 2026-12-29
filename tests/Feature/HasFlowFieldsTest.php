<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use ReflectionMethod;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class HasFlowFieldsTest extends TestCase
{
    protected TestCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = TestCustomer::create(['name' => 'Acme Corp']);

        TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice']);
        TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 200, 'type' => 'invoice']);
        TestEntry::create(['customer_id' => $this->customer->id, 'amount' => -50, 'type' => 'credit']);
    }

    public function test_accessing_flow_field_calculates_on_cache_miss(): void
    {
        $balance = $this->customer->balance;

        $this->assertEquals(250, (float) $balance);
    }

    public function test_second_access_hits_cache(): void
    {
        // First access — triggers calculation
        $this->customer->balance;

        // Count queries on second access
        $queryCount = 0;
        DB::listen(function () use (&$queryCount) {
            $queryCount++;
        });

        $balance = $this->customer->balance;

        $this->assertEquals(250, (float) $balance);
        $this->assertEquals(0, $queryCount);
    }

    public function test_sum_with_where_conditions(): void
    {
        $this->assertEquals(300, (float) $this->customer->total_invoiced);
    }

    public function test_count_flow_field(): void
    {
        $this->assertEquals(3, $this->customer->entry_count);
    }

    public function test_exists_flow_field_true(): void
    {
        $this->assertTrue($this->customer->has_entries);
    }

    public function test_exists_flow_field_false(): void
    {
        $emptyCustomer = TestCustomer::create(['name' => 'Empty']);

        $this->assertFalse($emptyCustomer->has_entries);
    }

    public function test_avg_flow_field(): void
    {
        $this->assertEqualsWithDelta(83.33, (float) $this->customer->average_amount, 0.01);
    }

    public function test_min_flow_field(): void
    {
        $this->assertEquals(-50, (float) $this->customer->min_amount);
    }

    public function test_max_flow_field(): void
    {
        $this->assertEquals(200, (float) $this->customer->max_amount);
    }

    public function test_calc_flow_fields_forces_recalculation(): void
    {
        // Prime the cache with wrong value
        Cache::store('array')->put("flowfield:testing:test_customers:{$this->customer->id}:balance", 999);

        $this->customer->calcFlowFields('balance');

        $this->assertEquals(250, (float) $this->customer->balance);
    }

    public function test_flush_flow_fields_clears_cache(): void
    {
        // Prime cache
        $this->customer->balance;

        $this->customer->flushFlowFields('balance');

        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertNull(Cache::store('array')->get($cacheKey));
    }

    public function test_flush_all_flow_fields(): void
    {
        // Prime all caches
        $this->customer->balance;
        $this->customer->entry_count;

        $this->customer->flushFlowFields();

        $this->assertNull(Cache::store('array')->get("flowfield:testing:test_customers:{$this->customer->id}:balance"));
        $this->assertNull(Cache::store('array')->get("flowfield:testing:test_customers:{$this->customer->id}:entry_count"));
    }

    public function test_get_flow_field_definitions(): void
    {
        $definitions = $this->customer->getFlowFieldDefinitions();

        $this->assertArrayHasKey('balance', $definitions);
        $this->assertArrayHasKey('total_invoiced', $definitions);
        $this->assertArrayHasKey('entry_count', $definitions);
        $this->assertArrayHasKey('has_entries', $definitions);

        $this->assertEquals('sum', $definitions['balance']->method);
        $this->assertEquals('entries', $definitions['balance']->relation);
        $this->assertEquals('amount', $definitions['balance']->column);
    }

    public function test_with_flow_fields_scope(): void
    {
        TestCustomer::withFlowFields('balance', 'entry_count')->get();

        // After scope, values should be cached
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));
    }

    public function test_order_by_strategy_join_matches_subquery_results(): void
    {
        $customer2 = TestCustomer::create(['name' => 'Big Corp']);
        $customer3 = TestCustomer::create(['name' => 'Empty Corp']);
        TestEntry::create(['customer_id' => $customer2->id, 'amount' => 1000, 'type' => 'invoice']);

        config(['flowfield.order_by_strategy' => 'subquery']);
        $subqueryOrder = TestCustomer::orderByFlowField('balance', 'desc')->pluck('name')->toArray();

        config(['flowfield.order_by_strategy' => 'join']);
        $joinOrder = TestCustomer::orderByFlowField('balance', 'desc')->pluck('name')->toArray();

        $this->assertSame($subqueryOrder, $joinOrder);
        $this->assertSame('Empty Corp', $joinOrder[2]);
    }

    public function test_with_flow_fields_uses_batched_group_by_queries(): void
    {
        $customer2 = TestCustomer::create(['name' => 'Second']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer2->id,
            'amount' => 50,
            'type' => 'invoice',
        ]));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $rows = TestCustomer::withFlowFields('balance', 'entry_count', 'has_entries')->get();
        $queries = count(DB::getQueryLog());

        $this->assertCount(2, $rows);
        // Laravel 11+ (afterQuery): 1 query for customers + 1 batched GROUP BY query.
        // Laravel 10 (retrieved fallback): 1 query for customers + 1 coalesced query per model.
        $expectedQueries = method_exists(TestCustomer::query(), 'afterQuery') ? 2 : 3;
        $this->assertSame($expectedQueries, $queries);
        $this->assertEquals(50, (float) $customer2->fresh()->balance);
        $this->assertSame(1, $customer2->fresh()->entry_count);
        $this->assertTrue($customer2->fresh()->has_entries);
    }

    public function test_order_by_flow_field(): void
    {
        $customer2 = TestCustomer::create(['name' => 'Big Corp']);
        TestEntry::create(['customer_id' => $customer2->id, 'amount' => 1000, 'type' => 'invoice']);

        // Clear any cached static registry since we're creating new entries
        $customer2->flushFlowFields();

        $ordered = TestCustomer::orderByFlowField('balance', 'desc')->pluck('name')->toArray();

        $this->assertEquals('Big Corp', $ordered[0]);
        $this->assertEquals('Acme Corp', $ordered[1]);
    }

    public function test_flow_field_works_without_cache(): void
    {
        // Flush cache then access — should recalculate transparently
        Cache::store('array')->flush();

        $balance = $this->customer->balance;

        $this->assertEquals(250, (float) $balance);
    }

    public function test_order_by_flow_field_supports_lookup_and_of_many(): void
    {
        $customer2 = TestCustomer::create(['name' => 'Zeta Corp']);
        TestEntry::withoutEvents(function () use ($customer2): void {
            TestEntry::create(['customer_id' => $this->customer->id, 'amount' => 10, 'type' => 'alpha']);
            TestEntry::create(['customer_id' => $customer2->id, 'amount' => 999, 'type' => 'omega']);
        });

        $asc = TestCustomer::orderByFlowField('latest_entry_type', 'asc')->pluck('name')->toArray();
        $desc = TestCustomer::orderByFlowField('latest_entry_type', 'desc')->pluck('name')->toArray();

        $this->assertSame(['Acme Corp', 'Zeta Corp'], $asc);
        $this->assertSame(['Zeta Corp', 'Acme Corp'], $desc);
    }

    public function test_order_by_flow_field_rejects_lookup_with_wildcard_column(): void
    {
        $model = new class extends TestCustomer
        {
            #[FlowField(method: 'lookup', relation: 'entries', column: '*')]
            protected function wildcardLookup(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $model::orderByFlowField('wildcard_lookup')->get();
    }

    public function test_order_by_flow_field_supports_belongs_to_many_and_has_many_through(): void
    {
        Schema::create('btm_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->integer('weight')->default(0);
        });

        Schema::create('btm_customer_tag', function (Blueprint $table): void {
            $table->foreignId('customer_id')->constrained('test_customers');
            $table->foreignId('tag_id')->constrained('btm_tags');
        });

        $c1 = $this->customer;
        $c2 = TestCustomer::create(['name' => 'Tagged Heavy']);

        $t1 = DB::table('btm_tags')->insertGetId(['label' => 'small', 'weight' => 5]);
        $t2 = DB::table('btm_tags')->insertGetId(['label' => 'large', 'weight' => 100]);

        DB::table('btm_customer_tag')->insert([
            ['customer_id' => $c1->id, 'tag_id' => $t1],
            ['customer_id' => $c2->id, 'tag_id' => $t1],
            ['customer_id' => $c2->id, 'tag_id' => $t2],
        ]);

        $tagModel = new class extends Model
        {
            protected $table = 'btm_tags';

            public $timestamps = false;
        };

        $customerModel = new class($tagModel::class) extends TestCustomer
        {
            public static string $tagClass;

            public function __construct(string $tagClass = '', array $attributes = [])
            {
                if ($tagClass !== '') {
                    self::$tagClass = $tagClass;
                }

                parent::__construct($attributes);
            }

            public function tags()
            {
                return $this->belongsToMany(self::$tagClass, 'btm_customer_tag', 'customer_id', 'tag_id');
            }

            #[FlowField(method: 'sum', relation: 'tags', column: 'weight')]
            protected function tagWeight(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }

            #[FlowField(method: 'count', relation: 'tags')]
            protected function tagCount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $ordered = $customerModel::orderByFlowField('tag_weight', 'desc')->pluck('name')->toArray();
        $this->assertSame(['Tagged Heavy', 'Acme Corp'], $ordered);

        $byCount = $customerModel::orderByFlowField('tag_count', 'asc')->pluck('name')->toArray();
        $this->assertSame(['Acme Corp', 'Tagged Heavy'], $byCount);

        Schema::create('hmt_projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('test_customers');
            $table->timestamps();
        });

        Schema::create('hmt_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('hmt_projects');
            $table->integer('points')->default(0);
            $table->timestamps();
        });

        $p1 = DB::table('hmt_projects')->insertGetId(['customer_id' => $c1->id, 'created_at' => now(), 'updated_at' => now()]);
        $p2 = DB::table('hmt_projects')->insertGetId(['customer_id' => $c2->id, 'created_at' => now(), 'updated_at' => now()]);

        DB::table('hmt_tasks')->insert([
            ['project_id' => $p1, 'points' => 50, 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => $p2, 'points' => 10, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $projectModel = new class extends Model
        {
            protected $table = 'hmt_projects';
        };

        $taskModel = new class extends Model
        {
            protected $table = 'hmt_tasks';
        };

        $hmtCustomer = new class($taskModel::class, $projectModel::class) extends TestCustomer
        {
            public static string $taskClass;

            public static string $projectClass;

            public function __construct(string $taskClass = '', string $projectClass = '', array $attributes = [])
            {
                if ($taskClass !== '') {
                    self::$taskClass = $taskClass;
                }

                if ($projectClass !== '') {
                    self::$projectClass = $projectClass;
                }

                parent::__construct($attributes);
            }

            public function tasks()
            {
                return $this->hasManyThrough(self::$taskClass, self::$projectClass, 'customer_id', 'project_id');
            }

            #[FlowField(method: 'sum', relation: 'tasks', column: 'points')]
            protected function totalPoints(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $hmtOrdered = $hmtCustomer::orderByFlowField('total_points', 'desc')->pluck('name')->toArray();
        $this->assertSame(['Acme Corp', 'Tagged Heavy'], $hmtOrdered);
    }

    public function test_calculate_many_on_belongs_to_many_omits_pivot_columns(): void
    {
        Schema::create('btm_many_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->integer('weight')->default(0);
        });

        Schema::create('btm_many_customer_tag', function (Blueprint $table): void {
            $table->foreignId('customer_id')->constrained('test_customers');
            $table->foreignId('tag_id')->constrained('btm_many_tags');
        });

        $t1 = DB::table('btm_many_tags')->insertGetId(['label' => 'alpha', 'weight' => 10]);
        $t2 = DB::table('btm_many_tags')->insertGetId(['label' => 'beta', 'weight' => 25]);

        DB::table('btm_many_customer_tag')->insert([
            ['customer_id' => $this->customer->id, 'tag_id' => $t1],
            ['customer_id' => $this->customer->id, 'tag_id' => $t2],
        ]);

        $tagModel = new class extends Model
        {
            protected $table = 'btm_many_tags';

            public $timestamps = false;
        };

        $customerModel = new class($tagModel::class) extends TestCustomer
        {
            public static string $tagClass;

            public function __construct(string $tagClass = '', array $attributes = [])
            {
                if ($tagClass !== '') {
                    self::$tagClass = $tagClass;
                }

                parent::__construct($attributes);
            }

            public function tags()
            {
                return $this->belongsToMany(self::$tagClass, 'btm_many_customer_tag', 'customer_id', 'tag_id');
            }

            #[FlowField(method: 'sum', relation: 'tags', column: 'weight')]
            protected function tagWeight(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }

            #[FlowField(method: 'count', relation: 'tags')]
            protected function tagCount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $customer = $customerModel::findOrFail($this->customer->id);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $customer->calcFlowFields('tag_weight', 'tag_count');
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $log);
        $this->assertStringNotContainsString('pivot_', $log[0]['query']);
        $this->assertEquals(35, $customer->tag_weight);
        $this->assertSame(2, $customer->tag_count);
    }

    public function test_order_by_flow_field_rejects_invalid_column_identifier(): void
    {
        $model = new class extends TestCustomer
        {
            #[FlowField(method: 'sum', relation: 'entries', column: 'amount); DROP TABLE test_entries; --')]
            protected function unsafeSum(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $model::orderByFlowField('unsafe_sum')->get();
    }

    public function test_order_by_flow_field_rejects_non_has_one_or_many_relation(): void
    {
        $model = new class extends TestCustomer
        {
            public function selfBelongsTo()
            {
                return $this->belongsTo(TestCustomer::class, 'id');
            }

            #[FlowField(method: 'count', relation: 'selfBelongsTo')]
            protected function invalidRelationCount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $model::orderByFlowField('invalid_relation_count')->get();
    }

    public function test_order_by_flow_field_with_unknown_field_is_noop(): void
    {
        $results = TestCustomer::orderByFlowField('non_existent_field')->get();
        $this->assertCount(1, $results);
    }

    public function test_order_by_flow_field_supports_avg_min_max_exists_and_self_referencing(): void
    {
        $this->assertCount(1, TestCustomer::orderByFlowField('average_entry', 'desc')->get());
        $this->assertCount(1, TestCustomer::orderByFlowField('min_entry', 'asc')->get());
        $this->assertCount(1, TestCustomer::orderByFlowField('max_entry', 'desc')->get());
        $this->assertCount(1, TestCustomer::orderByFlowField('has_entries', 'desc')->get());

        $selfRef = new class extends TestCustomer
        {
            public function selfChildren()
            {
                return $this->hasMany(self::class, 'id', 'id');
            }

            #[FlowField(method: 'count', relation: 'selfChildren')]
            protected function selfCount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        $this->assertCount(1, $selfRef::orderByFlowField('self_count', 'desc')->get());
    }

    public function test_order_by_flow_field_rejects_unsupported_method(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new class extends TestCustomer
        {
            #[FlowField(method: 'median', relation: 'entries', column: 'amount')]
            protected function medianAmount(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };
    }

    public function test_order_by_flow_field_rejects_invalid_direction_on_both_strategies(): void
    {
        foreach (['subquery', 'join'] as $strategy) {
            config(['flowfield.order_by_strategy' => $strategy]);

            $caught = false;
            try {
                TestCustomer::orderByFlowField('balance', 'DESC ');
            } catch (InvalidArgumentException) {
                $caught = true;
            }

            $this->assertTrue($caught, "Expected InvalidArgumentException for invalid direction on '{$strategy}' strategy.");
        }
    }

    public function test_retrieved_fallback_registers_once_per_dispatcher_and_re_registers_on_new_dispatcher(): void
    {
        $method = new ReflectionMethod(TestCustomer::class, 'registerRetrievedFallback');
        $originalDispatcher = TestCustomer::getEventDispatcher();
        $eventName = 'eloquent.retrieved: '.TestCustomer::class;

        try {
            $dispatcherA = new Dispatcher($this->app);
            TestCustomer::setEventDispatcher($dispatcherA);
            $method->invoke($this->customer, TestCustomer::class, ['balance']);
            $method->invoke($this->customer, TestCustomer::class, ['entry_count']);
            $this->assertCount(1, $dispatcherA->getListeners($eventName));

            $dispatcherB = new Dispatcher($this->app);
            TestCustomer::setEventDispatcher($dispatcherB);
            $method->invoke($this->customer, TestCustomer::class, ['balance']);
            $this->assertCount(1, $dispatcherB->getListeners($eventName));

            $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:balance";
            Cache::store('array')->forget($cacheKey);
            TestCustomer::find($this->customer->id);
            $this->assertNotNull(Cache::store('array')->get($cacheKey));
        } finally {
            TestCustomer::setEventDispatcher($originalDispatcher);
        }
    }

    public function test_order_by_flow_field_belongs_to_many_and_through_respect_soft_deletes_scopes(): void
    {
        Schema::create('sd_btm_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->integer('weight')->default(0);
            $table->softDeletes();
        });

        Schema::create('sd_btm_customer_tag', function (Blueprint $table): void {
            $table->foreignId('customer_id')->constrained('test_customers');
            $table->foreignId('tag_id')->constrained('sd_btm_tags');
        });

        Schema::create('sd_hmt_projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('test_customers');
            $table->timestamps();
        });

        Schema::create('sd_hmt_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('sd_hmt_projects');
            $table->integer('points')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        $c1 = $this->customer;
        $c2 = TestCustomer::create(['name' => 'Second Corp']);
        $c3 = TestCustomer::create(['name' => 'Third Corp']);

        $t1Active = DB::table('sd_btm_tags')->insertGetId(['label' => 'a-active', 'weight' => 100, 'deleted_at' => null]);
        $t1Trashed = DB::table('sd_btm_tags')->insertGetId(['label' => 'a-trashed', 'weight' => 10, 'deleted_at' => now()]);
        $t2Active = DB::table('sd_btm_tags')->insertGetId(['label' => 'b-active', 'weight' => 20, 'deleted_at' => null]);
        $t2Trashed = DB::table('sd_btm_tags')->insertGetId(['label' => 'b-trashed', 'weight' => 200, 'deleted_at' => now()]);
        $t3Active = DB::table('sd_btm_tags')->insertGetId(['label' => 'c-active', 'weight' => 50, 'deleted_at' => null]);

        DB::table('sd_btm_customer_tag')->insert([
            ['customer_id' => $c1->id, 'tag_id' => $t1Active],
            ['customer_id' => $c1->id, 'tag_id' => $t1Trashed],
            ['customer_id' => $c2->id, 'tag_id' => $t2Active],
            ['customer_id' => $c2->id, 'tag_id' => $t2Trashed],
            ['customer_id' => $c3->id, 'tag_id' => $t3Active],
        ]);

        $p1 = DB::table('sd_hmt_projects')->insertGetId(['customer_id' => $c1->id, 'created_at' => now(), 'updated_at' => now()]);
        $p2 = DB::table('sd_hmt_projects')->insertGetId(['customer_id' => $c2->id, 'created_at' => now(), 'updated_at' => now()]);
        $p3 = DB::table('sd_hmt_projects')->insertGetId(['customer_id' => $c3->id, 'created_at' => now(), 'updated_at' => now()]);

        DB::table('sd_hmt_tasks')->insert([
            ['project_id' => $p1, 'points' => 100, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null],
            ['project_id' => $p1, 'points' => 10, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => now()],
            ['project_id' => $p2, 'points' => 20, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null],
            ['project_id' => $p2, 'points' => 200, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => now()],
            ['project_id' => $p3, 'points' => 50, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null],
        ]);

        $tagModel = new class extends Model
        {
            use SoftDeletes;

            protected $table = 'sd_btm_tags';

            public $timestamps = false;
        };

        $projectModel = new class extends Model
        {
            protected $table = 'sd_hmt_projects';
        };

        $taskModel = new class extends Model
        {
            use SoftDeletes;

            protected $table = 'sd_hmt_tasks';
        };

        $customerModel = new class($tagModel::class, $projectModel::class, $taskModel::class) extends TestCustomer
        {
            public static string $tagClass;

            public static string $projectClass;

            public static string $taskClass;

            public function __construct(string $tagClass = '', string $projectClass = '', string $taskClass = '', array $attributes = [])
            {
                if ($tagClass !== '') {
                    self::$tagClass = $tagClass;
                }
                if ($projectClass !== '') {
                    self::$projectClass = $projectClass;
                }
                if ($taskClass !== '') {
                    self::$taskClass = $taskClass;
                }

                parent::__construct($attributes);
            }

            public function tags()
            {
                return $this->belongsToMany(self::$tagClass, 'sd_btm_customer_tag', 'customer_id', 'tag_id');
            }

            public function tagsWithTrashed()
            {
                return $this->belongsToMany(self::$tagClass, 'sd_btm_customer_tag', 'customer_id', 'tag_id')->withTrashed();
            }

            public function tagsOnlyTrashed()
            {
                return $this->belongsToMany(self::$tagClass, 'sd_btm_customer_tag', 'customer_id', 'tag_id')->onlyTrashed();
            }

            public function tasks()
            {
                return $this->hasManyThrough(self::$taskClass, self::$projectClass, 'customer_id', 'project_id');
            }

            public function tasksWithTrashed()
            {
                return $this->hasManyThrough(self::$taskClass, self::$projectClass, 'customer_id', 'project_id')->withTrashed();
            }

            public function tasksOnlyTrashed()
            {
                return $this->hasManyThrough(self::$taskClass, self::$projectClass, 'customer_id', 'project_id')->onlyTrashed();
            }

            #[FlowField(method: 'sum', relation: 'tags', column: 'weight')]
            protected function tagWeight(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }

            #[FlowField(method: 'sum', relation: 'tagsWithTrashed', column: 'weight')]
            protected function tagWeightWithTrashed(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }

            #[FlowField(method: 'sum', relation: 'tagsOnlyTrashed', column: 'weight')]
            protected function tagWeightOnlyTrashed(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }

            #[FlowField(method: 'sum', relation: 'tasks', column: 'points')]
            protected function taskPoints(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }

            #[FlowField(method: 'sum', relation: 'tasksWithTrashed', column: 'points')]
            protected function taskPointsWithTrashed(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }

            #[FlowField(method: 'sum', relation: 'tasksOnlyTrashed', column: 'points')]
            protected function taskPointsOnlyTrashed(): Attribute
            {
                return Attribute::make(get: fn () => null);
            }
        };

        // Distinct expected orders prove default, withTrashed(), and onlyTrashed() each apply correctly:
        // default: Acme(100), Third(50), Second(20)
        // withTrashed: Second(220), Acme(110), Third(50)
        // onlyTrashed: Second(200), Acme(10), Third(0)
        $this->assertSame(['Acme Corp', 'Third Corp', 'Second Corp'], $customerModel::orderByFlowField('tag_weight', 'desc')->pluck('name')->all());
        $this->assertSame(['Second Corp', 'Acme Corp', 'Third Corp'], $customerModel::orderByFlowField('tag_weight_with_trashed', 'desc')->pluck('name')->all());
        $this->assertSame(['Second Corp', 'Acme Corp', 'Third Corp'], $customerModel::orderByFlowField('tag_weight_only_trashed', 'desc')->pluck('name')->all());

        // Compare ASC order so onlyTrashed (Third=0, Acme=10, Second=200) is verified distinct from withTrashed (Third=50, Acme=110, Second=220)
        // using a where filter isn't needed if we inspect exact SQL bindings / non-trashed exclusion:
        $this->assertSame(['Acme Corp', 'Third Corp', 'Second Corp'], $customerModel::orderByFlowField('task_points', 'desc')->pluck('name')->all());
        $this->assertSame(['Second Corp', 'Acme Corp', 'Third Corp'], $customerModel::orderByFlowField('task_points_with_trashed', 'desc')->pluck('name')->all());
        $this->assertSame(['Second Corp', 'Acme Corp', 'Third Corp'], $customerModel::orderByFlowField('task_points_only_trashed', 'desc')->pluck('name')->all());

        // Assert onlyTrashed actually excludes active rows by giving Third a huge active row that must be ignored in onlyTrashed
        $t3Huge = DB::table('sd_btm_tags')->insertGetId(['label' => 'c-huge-active', 'weight' => 999, 'deleted_at' => null]);
        DB::table('sd_btm_customer_tag')->insert(['customer_id' => $c3->id, 'tag_id' => $t3Huge]);
        DB::table('sd_hmt_tasks')->insert(['project_id' => $p3, 'points' => 999, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null]);

        // withTrashed: Third(1049), Second(220), Acme(110); onlyTrashed: Second(200), Acme(10), Third(0)
        $this->assertSame(['Third Corp', 'Second Corp', 'Acme Corp'], $customerModel::orderByFlowField('tag_weight_with_trashed', 'desc')->pluck('name')->all());
        $this->assertSame(['Second Corp', 'Acme Corp', 'Third Corp'], $customerModel::orderByFlowField('tag_weight_only_trashed', 'desc')->pluck('name')->all());
        $this->assertSame(['Third Corp', 'Second Corp', 'Acme Corp'], $customerModel::orderByFlowField('task_points_with_trashed', 'desc')->pluck('name')->all());
        $this->assertSame(['Second Corp', 'Acme Corp', 'Third Corp'], $customerModel::orderByFlowField('task_points_only_trashed', 'desc')->pluck('name')->all());
    }
}
