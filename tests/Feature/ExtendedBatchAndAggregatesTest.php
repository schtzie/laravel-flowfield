<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Tests\TestCase;

class ExtendedBatchAndAggregatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('eb_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('eb_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('eb_accounts');
            $table->integer('amount');
            $table->timestamps();
        });

        Schema::create('eb_labels', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('weight');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('eb_account_label', function (Blueprint $table): void {
            $table->foreignId('account_id')->constrained('eb_accounts');
            $table->foreignId('label_id')->constrained('eb_labels');
            $table->integer('sort_order')->default(0);
        });

        Schema::create('eb_posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('eb_clips', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('eb_labelables', function (Blueprint $table): void {
            $table->foreignId('label_id')->constrained('eb_labels');
            $table->unsignedBigInteger('labelable_id');
            $table->string('labelable_type');
        });

        Schema::create('eb_projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('eb_accounts');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('eb_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('eb_projects');
            $table->integer('points');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('eb_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('price');
            $table->timestamps();
        });

        Schema::create('eb_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('eb_accounts');
            $table->foreignId('plan_id')->constrained('eb_plans');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_minor_aggregates_across_calculate_calculate_many_and_calculate_batch(): void
    {
        $dup = EbAccount::create(['name' => 'Dup']);
        $single = EbAccount::create(['name' => 'Single']);
        $empty = EbAccount::create(['name' => 'Empty']);

        // Distinct values for Dup: 10, 20 -> sum=30, avg=15 (raw: sum=40, avg=13.33).
        EbLedgerEntry::create(['account_id' => $dup->id, 'amount' => 10]);
        EbLedgerEntry::create(['account_id' => $dup->id, 'amount' => 10]);
        EbLedgerEntry::create(['account_id' => $dup->id, 'amount' => 20]);

        EbLedgerEntry::create(['account_id' => $single->id, 'amount' => 40]);

        $defs = EbAccount::getFlowFieldDefinitions();
        $subset = [
            'has_no_entries' => $defs['has_no_entries'],
            'avg_alias_amount' => $defs['avg_alias_amount'],
            'distinct_amount_sum' => $defs['distinct_amount_sum'],
            'distinct_amount_avg' => $defs['distinct_amount_avg'],
            'distinct_amount_average' => $defs['distinct_amount_average'],
        ];

        // calculate()
        $this->assertFalse(FlowFieldCalculator::calculate($dup, $defs['has_no_entries']));
        $this->assertTrue(FlowFieldCalculator::calculate($empty, $defs['has_no_entries']));
        $this->assertEqualsWithDelta(13.33, (float) FlowFieldCalculator::calculate($dup, $defs['avg_alias_amount']), 0.01);
        $this->assertNull(FlowFieldCalculator::calculate($empty, $defs['avg_alias_amount']));
        $this->assertEquals(30, FlowFieldCalculator::calculate($dup, $defs['distinct_amount_sum']));
        $this->assertEquals(15, (float) FlowFieldCalculator::calculate($dup, $defs['distinct_amount_avg']));
        $this->assertEquals(15, (float) FlowFieldCalculator::calculate($dup, $defs['distinct_amount_average']));

        // calculateMany() coalesces all 5 into 1 SQL query.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $many = FlowFieldCalculator::calculateMany($dup, $subset);
        $manyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $manyQueries);
        $this->assertFalse($many['has_no_entries']);
        $this->assertEqualsWithDelta(13.33, (float) $many['avg_alias_amount'], 0.01);
        $this->assertEquals(30, $many['distinct_amount_sum']);
        $this->assertEquals(15, (float) $many['distinct_amount_avg']);
        $this->assertEquals(15, (float) $many['distinct_amount_average']);

        // calculateBatch() computes all 3 accounts in 1 SQL query.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = FlowFieldCalculator::calculateBatch([$dup, $single, $empty], $subset);
        $batchQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $batchQueries);

        $this->assertFalse($batch[(string) $dup->id]['has_no_entries']);
        $this->assertEqualsWithDelta(13.33, (float) $batch[(string) $dup->id]['avg_alias_amount'], 0.01);
        $this->assertEquals(30, $batch[(string) $dup->id]['distinct_amount_sum']);
        $this->assertEquals(15, (float) $batch[(string) $dup->id]['distinct_amount_avg']);
        $this->assertEquals(15, (float) $batch[(string) $dup->id]['distinct_amount_average']);

        $this->assertFalse($batch[(string) $single->id]['has_no_entries']);
        $this->assertEquals(40, (float) $batch[(string) $single->id]['avg_alias_amount']);
        $this->assertEquals(40, $batch[(string) $single->id]['distinct_amount_sum']);
        $this->assertEquals(40, (float) $batch[(string) $single->id]['distinct_amount_avg']);

        $this->assertTrue($batch[(string) $empty->id]['has_no_entries']);
        $this->assertNull($batch[(string) $empty->id]['avg_alias_amount']);
        $this->assertEquals(0, $batch[(string) $empty->id]['distinct_amount_sum']);
        $this->assertNull($batch[(string) $empty->id]['distinct_amount_avg']);
    }

    public function test_order_by_flow_field_minor_aggregates_for_subquery_and_join_strategies(): void
    {
        $lowDistinct = EbAccount::create(['name' => 'LowDistinct']);
        $highDistinct = EbAccount::create(['name' => 'HighDistinct']);
        $empty = EbAccount::create(['name' => 'Empty']);

        // LowDistinct: raw sum=300, distinct sum=100, raw avg=100, distinct avg=100.
        EbLedgerEntry::create(['account_id' => $lowDistinct->id, 'amount' => 100]);
        EbLedgerEntry::create(['account_id' => $lowDistinct->id, 'amount' => 100]);
        EbLedgerEntry::create(['account_id' => $lowDistinct->id, 'amount' => 100]);

        // HighDistinct: raw sum=250, distinct sum=250, raw avg=125, distinct avg=125.
        EbLedgerEntry::create(['account_id' => $highDistinct->id, 'amount' => 120]);
        EbLedgerEntry::create(['account_id' => $highDistinct->id, 'amount' => 130]);

        // Additional account to distinguish average alias from distinct_amount_avg.
        $skewed = EbAccount::create(['name' => 'Skewed']);
        // Raw avg = (10 + 10 + 280) / 3 = 100; distinct avg = (10 + 280) / 2 = 145; distinct sum = 290.
        EbLedgerEntry::create(['account_id' => $skewed->id, 'amount' => 10]);
        EbLedgerEntry::create(['account_id' => $skewed->id, 'amount' => 10]);
        EbLedgerEntry::create(['account_id' => $skewed->id, 'amount' => 280]);

        foreach (['subquery', 'join'] as $strategy) {
            config(['flowfield.order_by_strategy' => $strategy]);

            // doesnt_exist: Empty=1 must lead in desc and trail in asc.
            $descNoEntries = EbAccount::orderByFlowField('has_no_entries', 'desc')->pluck('name')->all();
            $ascNoEntries = EbAccount::orderByFlowField('has_no_entries', 'asc')->pluck('name')->all();
            $this->assertSame('Empty', $descNoEntries[0], "Strategy {$strategy} desc failed for doesnt_exist");
            $this->assertSame('Empty', $ascNoEntries[3], "Strategy {$strategy} asc failed for doesnt_exist");

            // average alias: HighDistinct(125), then LowDistinct/Skewed(100), Empty(null).
            $descAvg = EbAccount::orderByFlowField('avg_alias_amount', 'desc')->pluck('name')->all();
            $this->assertSame('HighDistinct', $descAvg[0], "Strategy {$strategy} failed for average desc");

            // distinct sum: Skewed(290), HighDistinct(250), LowDistinct(100), Empty(0).
            $descDistinctSum = EbAccount::orderByFlowField('distinct_amount_sum', 'desc')->pluck('name')->all();
            $this->assertSame(
                ['Skewed', 'HighDistinct', 'LowDistinct', 'Empty'],
                $descDistinctSum,
                "Strategy {$strategy} failed for distinct sum desc"
            );

            // distinct avg: Skewed(145), HighDistinct(125), LowDistinct(100), Empty(null).
            $descDistinctAvg = EbAccount::orderByFlowField('distinct_amount_avg', 'desc')->pluck('name')->all();
            $this->assertSame(
                ['Skewed', 'HighDistinct', 'LowDistinct'],
                array_slice($descDistinctAvg, 0, 3),
                "Strategy {$strategy} failed for distinct avg desc"
            );

            $descDistinctAverage = EbAccount::orderByFlowField('distinct_amount_average', 'desc')->pluck('name')->all();
            $this->assertSame(
                ['Skewed', 'HighDistinct', 'LowDistinct'],
                array_slice($descDistinctAverage, 0, 3),
                "Strategy {$strategy} failed for distinct average desc"
            );
        }
    }

    public function test_calculate_batch_belongs_to_many_uses_single_query_without_pivot_columns(): void
    {
        $a1 = EbAccount::create(['name' => 'A1']);
        $a2 = EbAccount::create(['name' => 'A2']);
        $a3 = EbAccount::create(['name' => 'A3']);

        $l1 = EbLabel::create(['name' => 'one', 'weight' => 10]);
        $l2 = EbLabel::create(['name' => 'two', 'weight' => 10]);
        $l3 = EbLabel::create(['name' => 'three', 'weight' => 30]);

        $a1->labels()->attach([$l1->id => ['sort_order' => 1], $l2->id => ['sort_order' => 2], $l3->id => ['sort_order' => 3]]);
        $a2->labels()->attach([$l1->id => ['sort_order' => 1]]);

        $defs = EbAccount::getFlowFieldDefinitions();
        $subset = [
            'label_weight_sum' => $defs['label_weight_sum'],
            'label_distinct_weight_sum' => $defs['label_distinct_weight_sum'],
            'label_count' => $defs['label_count'],
            'has_labels' => $defs['has_labels'],
            'has_no_labels' => $defs['has_no_labels'],
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = FlowFieldCalculator::calculateBatch([$a1, $a2, $a3], $subset);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $selectClause = $this->extractSelectClause($queries[0]['query']);
        $this->assertStringNotContainsString('pivot_', strtolower($selectClause));

        $this->assertEquals(50, $batch[(string) $a1->id]['label_weight_sum']);
        $this->assertEquals(40, $batch[(string) $a1->id]['label_distinct_weight_sum']);
        $this->assertSame(3, $batch[(string) $a1->id]['label_count']);
        $this->assertTrue($batch[(string) $a1->id]['has_labels']);
        $this->assertFalse($batch[(string) $a1->id]['has_no_labels']);

        $this->assertEquals(10, $batch[(string) $a2->id]['label_weight_sum']);
        $this->assertSame(1, $batch[(string) $a2->id]['label_count']);
        $this->assertTrue($batch[(string) $a2->id]['has_labels']);
        $this->assertFalse($batch[(string) $a2->id]['has_no_labels']);

        $this->assertEquals(0, $batch[(string) $a3->id]['label_weight_sum']);
        $this->assertSame(0, $batch[(string) $a3->id]['label_count']);
        $this->assertFalse($batch[(string) $a3->id]['has_labels']);
        $this->assertTrue($batch[(string) $a3->id]['has_no_labels']);
    }

    public function test_calculate_batch_morph_to_many_and_morphed_by_many_isolate_morph_types(): void
    {
        $post1 = EbPost::create(['id' => 1, 'title' => 'Post 1']);
        $post2 = EbPost::create(['id' => 2, 'title' => 'Post 2']);
        $clip1 = EbClip::create(['id' => 1, 'title' => 'Clip 1']);
        $clip2 = EbClip::create(['id' => 2, 'title' => 'Clip 2']);

        $t1 = EbLabel::create(['name' => 'php', 'weight' => 10]);
        $t2 = EbLabel::create(['name' => 'laravel', 'weight' => 25]);
        $t3 = EbLabel::create(['name' => 'video', 'weight' => 100]);
        $unused = EbLabel::create(['name' => 'unused', 'weight' => 5]);

        $post1->labels()->attach([$t1->id, $t2->id]);
        $clip1->labels()->attach([$t3->id]);

        // MorphToMany batch on posts.
        $postDefs = EbPost::getFlowFieldDefinitions();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $postBatch = FlowFieldCalculator::calculateBatch([$post1, $post2], $postDefs);
        $postQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $postQueries);
        $this->assertStringNotContainsString('pivot_', strtolower($this->extractSelectClause($postQueries[0]['query'])));
        $this->assertEquals(35, $postBatch['1']['label_weight_sum']);
        $this->assertSame(2, $postBatch['1']['label_count']);
        $this->assertFalse($postBatch['1']['has_no_labels']);
        $this->assertEquals(0, $postBatch['2']['label_weight_sum']);
        $this->assertSame(0, $postBatch['2']['label_count']);
        $this->assertTrue($postBatch['2']['has_no_labels']);

        // MorphToMany batch on clips sharing identical IDs 1 and 2.
        $clipDefs = EbClip::getFlowFieldDefinitions();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $clipBatch = FlowFieldCalculator::calculateBatch([$clip1, $clip2], $clipDefs);
        $clipQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $clipQueries);
        $this->assertStringNotContainsString('pivot_', strtolower($this->extractSelectClause($clipQueries[0]['query'])));
        $this->assertEquals(100, $clipBatch['1']['label_weight_sum']);
        $this->assertSame(1, $clipBatch['1']['label_count']);
        $this->assertEquals(0, $clipBatch['2']['label_weight_sum']);
        $this->assertTrue($clipBatch['2']['has_no_labels']);

        // MorphedByMany batch on labels.
        $labelDefs = EbLabel::getFlowFieldDefinitions();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $labelBatch = FlowFieldCalculator::calculateBatch([$t1, $t3, $unused], [
            'post_count' => $labelDefs['post_count'],
            'has_no_posts' => $labelDefs['has_no_posts'],
        ]);
        $labelQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $labelQueries);
        $this->assertStringNotContainsString('pivot_', strtolower($this->extractSelectClause($labelQueries[0]['query'])));
        $this->assertSame(1, $labelBatch[(string) $t1->id]['post_count']);
        $this->assertFalse($labelBatch[(string) $t1->id]['has_no_posts']);
        $this->assertSame(0, $labelBatch[(string) $t3->id]['post_count']);
        $this->assertTrue($labelBatch[(string) $t3->id]['has_no_posts']);
        $this->assertSame(0, $labelBatch[(string) $unused->id]['post_count']);
        $this->assertTrue($labelBatch[(string) $unused->id]['has_no_posts']);
    }

    public function test_calculate_batch_has_many_through_respects_soft_deletes_in_single_query(): void
    {
        $a1 = EbAccount::create(['name' => 'Active']);
        $a2 = EbAccount::create(['name' => 'Mixed']);
        $a3 = EbAccount::create(['name' => 'DeletedProject']);
        $a4 = EbAccount::create(['name' => 'Empty']);

        $p1 = EbProject::create(['account_id' => $a1->id, 'name' => 'P1']);
        $p2 = EbProject::create(['account_id' => $a2->id, 'name' => 'P2']);
        $p3 = EbProject::create(['account_id' => $a3->id, 'name' => 'P3']);

        EbTask::create(['project_id' => $p1->id, 'points' => 10]);
        EbTask::create(['project_id' => $p1->id, 'points' => 20]);

        EbTask::create(['project_id' => $p2->id, 'points' => 5]);
        $trashedTask = EbTask::create(['project_id' => $p2->id, 'points' => 50]);
        $trashedTask->delete();

        EbTask::create(['project_id' => $p3->id, 'points' => 99]);
        $p3->delete();

        $defs = EbAccount::getFlowFieldDefinitions();
        $accounts = [$a1, $a2, $a3, $a4];

        // Default scope excludes soft-deleted tasks and soft-deleted through-parent.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $defaultBatch = FlowFieldCalculator::calculateBatch($accounts, [
            'task_points' => $defs['task_points'],
            'task_count' => $defs['task_count'],
            'has_no_tasks' => $defs['has_no_tasks'],
        ]);
        $defaultQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $defaultQueries);
        $this->assertEquals(30, $defaultBatch[(string) $a1->id]['task_points']);
        $this->assertSame(2, $defaultBatch[(string) $a1->id]['task_count']);
        $this->assertFalse($defaultBatch[(string) $a1->id]['has_no_tasks']);
        $this->assertEquals(5, $defaultBatch[(string) $a2->id]['task_points']);
        $this->assertEquals(0, $defaultBatch[(string) $a3->id]['task_points']);
        $this->assertTrue($defaultBatch[(string) $a3->id]['has_no_tasks']);
        $this->assertEquals(0, $defaultBatch[(string) $a4->id]['task_points']);
        $this->assertTrue($defaultBatch[(string) $a4->id]['has_no_tasks']);

        // withTrashed() on related model includes trashed task but still respects soft-deleted through-parent.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $withTrashedBatch = FlowFieldCalculator::calculateBatch($accounts, [
            'task_points_with_trashed' => $defs['task_points_with_trashed'],
        ]);
        $withTrashedQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $withTrashedQueries);
        $this->assertEquals(30, $withTrashedBatch[(string) $a1->id]['task_points_with_trashed']);
        $this->assertEquals(55, $withTrashedBatch[(string) $a2->id]['task_points_with_trashed']);
        $this->assertEquals(0, $withTrashedBatch[(string) $a3->id]['task_points_with_trashed']);
        $this->assertEquals(0, $withTrashedBatch[(string) $a4->id]['task_points_with_trashed']);

        // onlyTrashed() on related model excludes active tasks.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $onlyTrashedBatch = FlowFieldCalculator::calculateBatch($accounts, [
            'task_points_only_trashed' => $defs['task_points_only_trashed'],
        ]);
        $onlyTrashedQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $onlyTrashedQueries);
        $this->assertEquals(0, $onlyTrashedBatch[(string) $a1->id]['task_points_only_trashed']);
        $this->assertEquals(50, $onlyTrashedBatch[(string) $a2->id]['task_points_only_trashed']);
        $this->assertEquals(0, $onlyTrashedBatch[(string) $a3->id]['task_points_only_trashed']);
        $this->assertEquals(0, $onlyTrashedBatch[(string) $a4->id]['task_points_only_trashed']);
    }

    public function test_calculate_batch_has_one_through_uses_single_query(): void
    {
        $starter = EbPlan::create(['name' => 'Starter', 'price' => 25]);
        $pro = EbPlan::create(['name' => 'Pro', 'price' => 99]);

        $a1 = EbAccount::create(['name' => 'ProAccount']);
        $a2 = EbAccount::create(['name' => 'StarterAccount']);
        $a3 = EbAccount::create(['name' => 'DeletedSubAccount']);
        $a4 = EbAccount::create(['name' => 'NoSubAccount']);

        EbSubscription::create(['account_id' => $a1->id, 'plan_id' => $pro->id]);
        EbSubscription::create(['account_id' => $a2->id, 'plan_id' => $starter->id]);
        $deleted = EbSubscription::create(['account_id' => $a3->id, 'plan_id' => $pro->id]);
        $deleted->delete();

        $defs = EbAccount::getFlowFieldDefinitions();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = FlowFieldCalculator::calculateBatch([$a1, $a2, $a3, $a4], [
            'plan_price_sum' => $defs['plan_price_sum'],
            'has_no_plan' => $defs['has_no_plan'],
        ]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertEquals(99, $batch[(string) $a1->id]['plan_price_sum']);
        $this->assertFalse($batch[(string) $a1->id]['has_no_plan']);
        $this->assertEquals(25, $batch[(string) $a2->id]['plan_price_sum']);
        $this->assertFalse($batch[(string) $a2->id]['has_no_plan']);
        $this->assertEquals(0, $batch[(string) $a3->id]['plan_price_sum']);
        $this->assertTrue($batch[(string) $a3->id]['has_no_plan']);
        $this->assertEquals(0, $batch[(string) $a4->id]['plan_price_sum']);
        $this->assertTrue($batch[(string) $a4->id]['has_no_plan']);
    }

    public function test_with_flow_fields_batches_extended_relations(): void
    {
        $a1 = EbAccount::create(['name' => 'One']);
        $a2 = EbAccount::create(['name' => 'Two']);
        $a3 = EbAccount::create(['name' => 'Three']);

        $label = EbLabel::create(['name' => 'core', 'weight' => 15]);
        $plan = EbPlan::create(['name' => 'Basic', 'price' => 30]);
        $a1->labels()->attach([$label->id]);
        EbSubscription::create(['account_id' => $a1->id, 'plan_id' => $plan->id]);

        $p1 = EbProject::create(['account_id' => $a1->id, 'name' => 'P1']);
        EbTask::create(['project_id' => $p1->id, 'points' => 7]);

        $post1 = EbPost::create(['title' => 'P1']);
        $post2 = EbPost::create(['title' => 'P2']);
        $post1->labels()->attach([$label->id]);

        $hasAfterQuery = method_exists(EbAccount::query(), 'afterQuery');

        // BelongsToMany
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = EbAccount::withFlowFields('label_weight_sum', 'has_no_labels')->get();
        $btmQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(3, $rows);
        $this->assertSame($hasAfterQuery ? 2 : 4, $btmQueries);

        // HasManyThrough
        DB::flushQueryLog();
        DB::enableQueryLog();
        EbAccount::withFlowFields('task_points', 'has_no_tasks')->get();
        $hmtQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($hasAfterQuery ? 2 : 4, $hmtQueries);

        // HasOneThrough
        DB::flushQueryLog();
        DB::enableQueryLog();
        EbAccount::withFlowFields('plan_price_sum', 'has_no_plan')->get();
        $hotQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($hasAfterQuery ? 2 : 4, $hotQueries);

        // MorphToMany
        DB::flushQueryLog();
        DB::enableQueryLog();
        $posts = EbPost::withFlowFields('label_weight_sum', 'has_no_labels')->get();
        $mtmQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(2, $posts);
        $this->assertSame($hasAfterQuery ? 2 : 3, $mtmQueries);

        // Verify hydrated values from batch warm hit cache.
        $this->assertEquals(15, $a1->label_weight_sum);
        $this->assertTrue($a2->has_no_labels);
        $this->assertEquals(7, $a1->task_points);
        $this->assertTrue($a3->has_no_tasks);
        $this->assertEquals(30, $a1->plan_price_sum);
        $this->assertTrue($a2->has_no_plan);
        $this->assertEquals(15, $post1->label_weight_sum);
        $this->assertTrue($post2->has_no_labels);
    }

    private function extractSelectClause(string $sql): string
    {
        if (preg_match('/^\s*select\s+(.*?)\s+from\s+/is', $sql, $matches) === 1) {
            return $matches[1];
        }

        $this->fail("Unable to extract SELECT clause from SQL: {$sql}");
    }
}

class EbLedgerEntry extends Model
{
    protected $table = 'eb_ledger_entries';

    protected $guarded = [];
}

class EbPlan extends Model
{
    protected $table = 'eb_plans';

    protected $guarded = [];
}

class EbSubscription extends Model
{
    use SoftDeletes;

    protected $table = 'eb_subscriptions';

    protected $guarded = [];
}

class EbProject extends Model
{
    use SoftDeletes;

    protected $table = 'eb_projects';

    protected $guarded = [];
}

class EbTask extends Model
{
    use SoftDeletes;

    protected $table = 'eb_tasks';

    protected $guarded = [];
}

class EbAccount extends Model
{
    use HasFlowFields;

    protected $table = 'eb_accounts';

    protected $guarded = [];

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(EbLedgerEntry::class, 'account_id');
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(EbLabel::class, 'eb_account_label', 'account_id', 'label_id')
            ->withPivot('sort_order');
    }

    public function tasks(): HasManyThrough
    {
        return $this->hasManyThrough(EbTask::class, EbProject::class, 'account_id', 'project_id');
    }

    public function tasksWithTrashed(): HasManyThrough
    {
        return $this->hasManyThrough(EbTask::class, EbProject::class, 'account_id', 'project_id')
            ->withTrashed();
    }

    public function tasksOnlyTrashed(): HasManyThrough
    {
        return $this->hasManyThrough(EbTask::class, EbProject::class, 'account_id', 'project_id')
            ->onlyTrashed();
    }

    public function plan(): HasOneThrough
    {
        return $this->hasOneThrough(EbPlan::class, EbSubscription::class, 'account_id', 'id', 'id', 'plan_id');
    }

    #[FlowField(method: 'doesnt_exist', relation: 'ledgerEntries')]
    protected function hasNoEntries(): void {}

    #[FlowField(method: 'average', relation: 'ledgerEntries', column: 'amount')]
    protected function avgAliasAmount(): void {}

    #[FlowField(method: 'sum', relation: 'ledgerEntries', column: 'amount', distinct: true)]
    protected function distinctAmountSum(): void {}

    #[FlowField(method: 'avg', relation: 'ledgerEntries', column: 'amount', distinct: true)]
    protected function distinctAmountAvg(): void {}

    #[FlowField(method: 'average', relation: 'ledgerEntries', column: 'amount', distinct: true)]
    protected function distinctAmountAverage(): void {}

    #[FlowField(method: 'sum', relation: 'labels', column: 'weight')]
    protected function labelWeightSum(): void {}

    #[FlowField(method: 'sum', relation: 'labels', column: 'weight', distinct: true)]
    protected function labelDistinctWeightSum(): void {}

    #[FlowField(method: 'count', relation: 'labels', column: 'eb_labels.id')]
    protected function labelCount(): void {}

    #[FlowField(method: 'exists', relation: 'labels')]
    protected function hasLabels(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'labels')]
    protected function hasNoLabels(): void {}

    #[FlowField(method: 'sum', relation: 'tasks', column: 'points')]
    protected function taskPoints(): void {}

    #[FlowField(method: 'count', relation: 'tasks', column: 'eb_tasks.id')]
    protected function taskCount(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'tasks')]
    protected function hasNoTasks(): void {}

    #[FlowField(method: 'sum', relation: 'tasksWithTrashed', column: 'points')]
    protected function taskPointsWithTrashed(): void {}

    #[FlowField(method: 'sum', relation: 'tasksOnlyTrashed', column: 'points')]
    protected function taskPointsOnlyTrashed(): void {}

    #[FlowField(method: 'sum', relation: 'plan', column: 'price')]
    protected function planPriceSum(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'plan')]
    protected function hasNoPlan(): void {}
}

class EbPost extends Model
{
    use HasFlowFields;

    protected $table = 'eb_posts';

    protected $guarded = [];

    public function labels(): MorphToMany
    {
        return $this->morphToMany(EbLabel::class, 'labelable', 'eb_labelables', 'labelable_id', 'label_id');
    }

    #[FlowField(method: 'sum', relation: 'labels', column: 'weight')]
    protected function labelWeightSum(): void {}

    #[FlowField(method: 'count', relation: 'labels', column: 'eb_labels.id')]
    protected function labelCount(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'labels')]
    protected function hasNoLabels(): void {}
}

class EbClip extends Model
{
    use HasFlowFields;

    protected $table = 'eb_clips';

    protected $guarded = [];

    public function labels(): MorphToMany
    {
        return $this->morphToMany(EbLabel::class, 'labelable', 'eb_labelables', 'labelable_id', 'label_id');
    }

    #[FlowField(method: 'sum', relation: 'labels', column: 'weight')]
    protected function labelWeightSum(): void {}

    #[FlowField(method: 'count', relation: 'labels', column: 'eb_labels.id')]
    protected function labelCount(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'labels')]
    protected function hasNoLabels(): void {}
}

class EbLabel extends Model
{
    use HasFlowFields;
    use SoftDeletes;

    protected $table = 'eb_labels';

    protected $guarded = [];

    public function posts(): MorphToMany
    {
        return $this->morphedByMany(EbPost::class, 'labelable', 'eb_labelables', 'label_id', 'labelable_id');
    }

    #[FlowField(method: 'count', relation: 'posts', column: 'eb_posts.id')]
    protected function postCount(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'posts')]
    protected function hasNoPosts(): void {}
}
