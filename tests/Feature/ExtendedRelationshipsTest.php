<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Support\FlowFieldDefinition;
use Schtzie\FlowField\Tests\TestCase;

class ExtendedRelationshipsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('ext_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('price');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('ext_orgs', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('ext_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('org_id')->constrained('ext_orgs');
            $table->foreignId('plan_id')->constrained('ext_plans');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('ext_articles', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('ext_videos', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('ext_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('weight');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('ext_taggables', function (Blueprint $table): void {
            $table->foreignId('tag_id')->constrained('ext_tags');
            $table->unsignedBigInteger('taggable_id');
            $table->string('taggable_type');
        });

        Schema::create('ext_covers', function (Blueprint $table): void {
            $table->id();
            $table->string('coverable_type');
            $table->unsignedBigInteger('coverable_id');
            $table->string('label');
            $table->integer('score');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_has_one_through_calculate_and_calculate_many(): void
    {
        $starter = ExtPlan::create(['name' => 'Starter', 'price' => 25]);
        $pro = ExtPlan::create(['name' => 'Pro', 'price' => 99]);

        $withPlan = ExtOrg::create(['name' => 'Acme']);
        $withoutPlan = ExtOrg::create(['name' => 'Empty']);
        $withOther = ExtOrg::create(['name' => 'Beta']);

        ExtSubscription::create(['org_id' => $withPlan->id, 'plan_id' => $pro->id]);
        ExtSubscription::create(['org_id' => $withOther->id, 'plan_id' => $starter->id]);

        $definitions = ExtOrg::getFlowFieldDefinitions();

        $this->assertSame(99, FlowFieldCalculator::calculate($withPlan, $definitions['plan_price']));
        $this->assertEquals(99, FlowFieldCalculator::calculate($withPlan, $definitions['plan_price_sum']));
        $this->assertSame(1, FlowFieldCalculator::calculate($withPlan, $definitions['plan_count']));
        $this->assertTrue(FlowFieldCalculator::calculate($withPlan, $definitions['has_plan']));

        $this->assertNull(FlowFieldCalculator::calculate($withoutPlan, $definitions['plan_price']));
        $this->assertEquals(0, FlowFieldCalculator::calculate($withoutPlan, $definitions['plan_price_sum']));
        $this->assertSame(0, FlowFieldCalculator::calculate($withoutPlan, $definitions['plan_count']));
        $this->assertFalse(FlowFieldCalculator::calculate($withoutPlan, $definitions['has_plan']));

        $batch = FlowFieldCalculator::calculateMany($withOther, [
            'plan_price' => $definitions['plan_price'],
            'plan_price_sum' => $definitions['plan_price_sum'],
            'plan_count' => $definitions['plan_count'],
            'has_plan' => $definitions['has_plan'],
        ]);

        $this->assertSame(25, $batch['plan_price']);
        $this->assertEquals(25, $batch['plan_price_sum']);
        $this->assertSame(1, $batch['plan_count']);
        $this->assertTrue($batch['has_plan']);
    }

    public function test_has_one_through_order_by_flow_field_asc_and_desc(): void
    {
        $cheap = ExtPlan::create(['name' => 'Cheap', 'price' => 10]);
        $mid = ExtPlan::create(['name' => 'Mid', 'price' => 50]);
        $expensive = ExtPlan::create(['name' => 'Expensive', 'price' => 120]);

        $orgMid = ExtOrg::create(['name' => 'MidOrg']);
        $orgExpensive = ExtOrg::create(['name' => 'ExpensiveOrg']);
        $orgCheap = ExtOrg::create(['name' => 'CheapOrg']);

        ExtSubscription::create(['org_id' => $orgMid->id, 'plan_id' => $mid->id]);
        ExtSubscription::create(['org_id' => $orgExpensive->id, 'plan_id' => $expensive->id]);
        ExtSubscription::create(['org_id' => $orgCheap->id, 'plan_id' => $cheap->id]);

        $asc = ExtOrg::orderByFlowField('plan_price_sum', 'asc')->pluck('name')->all();
        $desc = ExtOrg::orderByFlowField('plan_price_sum', 'desc')->pluck('name')->all();

        $this->assertSame(['CheapOrg', 'MidOrg', 'ExpensiveOrg'], $asc);
        $this->assertSame(['ExpensiveOrg', 'MidOrg', 'CheapOrg'], $desc);

        $lookupAsc = ExtOrg::orderByFlowField('plan_price', 'asc')->pluck('name')->all();
        $lookupDesc = ExtOrg::orderByFlowField('plan_price', 'desc')->pluck('name')->all();

        $this->assertSame(['CheapOrg', 'MidOrg', 'ExpensiveOrg'], $lookupAsc);
        $this->assertSame(['ExpensiveOrg', 'MidOrg', 'CheapOrg'], $lookupDesc);
    }

    public function test_has_one_through_soft_deletes_on_related_model(): void
    {
        $activeHigh = ExtPlan::create(['name' => 'ActiveHigh', 'price' => 100]);
        $activeLow = ExtPlan::create(['name' => 'ActiveLow', 'price' => 20]);
        $trashedHigh = ExtPlan::create(['name' => 'TrashedHigh', 'price' => 80]);
        $trashedLow = ExtPlan::create(['name' => 'TrashedLow', 'price' => 40]);

        $orgA = ExtOrg::create(['name' => 'ActiveHighOrg']);
        $orgB = ExtOrg::create(['name' => 'TrashedLowOrg']);
        $orgC = ExtOrg::create(['name' => 'TrashedHighOrg']);
        $orgD = ExtOrg::create(['name' => 'ActiveLowOrg']);

        ExtSubscription::create(['org_id' => $orgA->id, 'plan_id' => $activeHigh->id]);
        ExtSubscription::create(['org_id' => $orgB->id, 'plan_id' => $trashedLow->id]);
        ExtSubscription::create(['org_id' => $orgC->id, 'plan_id' => $trashedHigh->id]);
        ExtSubscription::create(['org_id' => $orgD->id, 'plan_id' => $activeLow->id]);

        $trashedHigh->delete();
        $trashedLow->delete();

        $this->assertSame(100, $orgA->plan_price);
        $this->assertNull($orgB->plan_price);
        $this->assertNull($orgC->plan_price);
        $this->assertSame(20, $orgD->plan_price);

        $this->assertSame(100, $orgA->plan_price_with_trashed);
        $this->assertSame(40, $orgB->plan_price_with_trashed);
        $this->assertSame(80, $orgC->plan_price_with_trashed);
        $this->assertSame(20, $orgD->plan_price_with_trashed);

        // Active plans must be excluded from onlyTrashed results.
        $this->assertNull($orgA->plan_price_only_trashed);
        $this->assertSame(40, $orgB->plan_price_only_trashed);
        $this->assertSame(80, $orgC->plan_price_only_trashed);
        $this->assertNull($orgD->plan_price_only_trashed);

        $defaultDesc = ExtOrg::orderByFlowField('plan_price_sum', 'desc')->pluck('name')->all();
        $this->assertSame(['ActiveHighOrg', 'ActiveLowOrg'], array_slice($defaultDesc, 0, 2));

        $withTrashedAsc = ExtOrg::orderByFlowField('plan_price_sum_with_trashed', 'asc')->pluck('name')->all();
        $withTrashedDesc = ExtOrg::orderByFlowField('plan_price_sum_with_trashed', 'desc')->pluck('name')->all();
        $this->assertSame(['ActiveLowOrg', 'TrashedLowOrg', 'TrashedHighOrg', 'ActiveHighOrg'], $withTrashedAsc);
        $this->assertSame(['ActiveHighOrg', 'TrashedHighOrg', 'TrashedLowOrg', 'ActiveLowOrg'], $withTrashedDesc);

        $onlyTrashedDesc = ExtOrg::orderByFlowField('plan_price_sum_only_trashed', 'desc')->pluck('name')->all();
        $this->assertSame(['TrashedHighOrg', 'TrashedLowOrg'], array_slice($onlyTrashedDesc, 0, 2));

        $onlyTrashedAsc = ExtOrg::orderByFlowField('plan_price_sum_only_trashed', 'asc')->pluck('name')->all();
        $this->assertSame(['TrashedLowOrg', 'TrashedHighOrg'], array_slice($onlyTrashedAsc, 2, 2));
    }

    public function test_has_one_through_soft_deletes_on_intermediate_model(): void
    {
        $plan = ExtPlan::create(['name' => 'Enterprise', 'price' => 250]);
        $activeOrg = ExtOrg::create(['name' => 'ActiveSubOrg']);
        $deletedSubOrg = ExtOrg::create(['name' => 'DeletedSubOrg']);

        ExtSubscription::create(['org_id' => $activeOrg->id, 'plan_id' => $plan->id]);
        $deletedSub = ExtSubscription::create(['org_id' => $deletedSubOrg->id, 'plan_id' => $plan->id]);
        $deletedSub->delete();

        $this->assertSame(250, $activeOrg->plan_price);
        $this->assertEquals(250, $activeOrg->plan_price_sum);
        $this->assertSame(1, $activeOrg->plan_count);
        $this->assertTrue($activeOrg->has_plan);

        $this->assertNull($deletedSubOrg->plan_price);
        $this->assertEquals(0, $deletedSubOrg->plan_price_sum);
        $this->assertSame(0, $deletedSubOrg->plan_count);
        $this->assertFalse($deletedSubOrg->has_plan);

        $desc = ExtOrg::orderByFlowField('plan_price_sum', 'desc')->pluck('name')->all();
        $this->assertSame(['ActiveSubOrg', 'DeletedSubOrg'], $desc);
    }

    public function test_morph_to_many_isolates_morph_types_with_identical_ids(): void
    {
        $article = ExtArticle::create(['id' => 1, 'title' => 'Article One']);
        $video = ExtVideo::create(['id' => 1, 'title' => 'Video One']);

        $phpTag = ExtTag::create(['name' => 'php', 'weight' => 10]);
        $laravelTag = ExtTag::create(['name' => 'laravel', 'weight' => 20]);
        $videoTag = ExtTag::create(['name' => 'video', 'weight' => 100]);

        $article->tags()->attach([$phpTag->id, $laravelTag->id]);
        $video->tags()->attach([$videoTag->id]);

        $this->assertSame(1, $article->id);
        $this->assertSame(1, $video->id);

        $this->assertEquals(30, $article->tag_weight_sum);
        $this->assertSame(2, $article->tag_count);
        $this->assertTrue($article->has_tags);

        $this->assertEquals(100, $video->tag_weight_sum);
        $this->assertSame(1, $video->tag_count);
        $this->assertTrue($video->has_tags);

        // MorphedByMany must likewise isolate articles and videos sharing ID 1.
        $this->assertSame(1, $phpTag->article_count);
        $this->assertSame(0, $phpTag->video_count);
        $this->assertSame(0, $videoTag->article_count);
        $this->assertSame(1, $videoTag->video_count);
    }

    public function test_morph_to_many_calculate_and_calculate_many_emit_single_query_without_pivot_columns(): void
    {
        $article = ExtArticle::create(['title' => 'Coalesce Article']);
        $emptyArticle = ExtArticle::create(['title' => 'Empty Article']);

        $t1 = ExtTag::create(['name' => 'alpha', 'weight' => 15]);
        $t2 = ExtTag::create(['name' => 'beta', 'weight' => 35]);

        $article->tags()->attach([$t1->id, $t2->id]);

        $definitions = ExtArticle::getFlowFieldDefinitions();

        $this->assertEquals(50, FlowFieldCalculator::calculate($article, $definitions['tag_weight_sum']));
        $this->assertSame(2, FlowFieldCalculator::calculate($article, $definitions['tag_count']));
        $this->assertTrue(FlowFieldCalculator::calculate($article, $definitions['has_tags']));

        $this->assertEquals(0, FlowFieldCalculator::calculate($emptyArticle, $definitions['tag_weight_sum']));
        $this->assertSame(0, FlowFieldCalculator::calculate($emptyArticle, $definitions['tag_count']));
        $this->assertFalse(FlowFieldCalculator::calculate($emptyArticle, $definitions['has_tags']));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $results = FlowFieldCalculator::calculateMany($article, [
            'tag_weight_sum' => $definitions['tag_weight_sum'],
            'tag_count' => $definitions['tag_count'],
            'has_tags' => $definitions['has_tags'],
        ]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(50, $results['tag_weight_sum']);
        $this->assertSame(2, $results['tag_count']);
        $this->assertTrue($results['has_tags']);
        $this->assertCount(1, $queries);

        $selectClause = $this->extractSelectClause($queries[0]['query']);
        $this->assertStringNotContainsString('pivot_', strtolower($selectClause));
    }

    public function test_morphed_by_many_calculate_and_calculate_many_emit_single_query_without_pivot_columns(): void
    {
        $tag = ExtTag::create(['name' => 'featured', 'weight' => 5]);
        $unusedTag = ExtTag::create(['name' => 'unused', 'weight' => 1]);

        $a1 = ExtArticle::create(['title' => 'First']);
        $a2 = ExtArticle::create(['title' => 'Second']);
        $v1 = ExtVideo::create(['title' => 'Clip']);

        $tag->articles()->attach([$a1->id, $a2->id]);
        $tag->videos()->attach([$v1->id]);

        $definitions = ExtTag::getFlowFieldDefinitions();

        $this->assertSame(2, FlowFieldCalculator::calculate($tag, $definitions['article_count']));
        $this->assertTrue(FlowFieldCalculator::calculate($tag, $definitions['has_articles']));
        $this->assertSame(1, FlowFieldCalculator::calculate($tag, $definitions['video_count']));
        $this->assertTrue(FlowFieldCalculator::calculate($tag, $definitions['has_videos']));

        $this->assertSame(0, FlowFieldCalculator::calculate($unusedTag, $definitions['article_count']));
        $this->assertFalse(FlowFieldCalculator::calculate($unusedTag, $definitions['has_articles']));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $results = FlowFieldCalculator::calculateMany($tag, [
            'article_count' => $definitions['article_count'],
            'has_articles' => $definitions['has_articles'],
        ]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(2, $results['article_count']);
        $this->assertTrue($results['has_articles']);
        $this->assertCount(1, $queries);

        $selectClause = $this->extractSelectClause($queries[0]['query']);
        $this->assertStringNotContainsString('pivot_', strtolower($selectClause));
    }

    public function test_morph_to_many_and_morphed_by_many_order_by_flow_field(): void
    {
        $light = ExtTag::create(['name' => 'light', 'weight' => 5]);
        $medium = ExtTag::create(['name' => 'medium', 'weight' => 25]);
        $heavy = ExtTag::create(['name' => 'heavy', 'weight' => 60]);

        $articleLow = ExtArticle::create(['title' => 'Low']);
        $articleHigh = ExtArticle::create(['title' => 'High']);
        $articleMid = ExtArticle::create(['title' => 'Mid']);

        $articleLow->tags()->attach([$light->id]);
        $articleMid->tags()->attach([$medium->id]);
        $articleHigh->tags()->attach([$heavy->id]);

        $this->assertSame(
            ['Low', 'Mid', 'High'],
            ExtArticle::orderByFlowField('tag_weight_sum', 'asc')->pluck('title')->all()
        );
        $this->assertSame(
            ['High', 'Mid', 'Low'],
            ExtArticle::orderByFlowField('tag_weight_sum', 'desc')->pluck('title')->all()
        );

        // Attach extra articles so each tag has a unique article count (heavy=3, medium=2, light=1).
        $extraOne = ExtArticle::create(['title' => 'ExtraOne']);
        $extraTwo = ExtArticle::create(['title' => 'ExtraTwo']);

        $heavy->articles()->attach([$extraOne->id, $extraTwo->id]);
        $medium->articles()->attach([$extraOne->id]);

        $this->assertSame(
            ['light', 'medium', 'heavy'],
            ExtTag::orderByFlowField('article_count', 'asc')->pluck('name')->all()
        );
        $this->assertSame(
            ['heavy', 'medium', 'light'],
            ExtTag::orderByFlowField('article_count', 'desc')->pluck('name')->all()
        );
    }

    public function test_morph_to_many_soft_deletes_default_with_trashed_and_only_trashed(): void
    {
        $articleA = ExtArticle::create(['title' => 'A']);
        $articleB = ExtArticle::create(['title' => 'B']);
        $articleC = ExtArticle::create(['title' => 'C']);

        $aActive = ExtTag::create(['name' => 'a-active', 'weight' => 100]);
        $aTrashed = ExtTag::create(['name' => 'a-trashed', 'weight' => 5]);
        $bActive = ExtTag::create(['name' => 'b-active', 'weight' => 20]);
        $bTrashed = ExtTag::create(['name' => 'b-trashed', 'weight' => 80]);
        $cActive = ExtTag::create(['name' => 'c-active', 'weight' => 50]);
        $cTrashed = ExtTag::create(['name' => 'c-trashed', 'weight' => 40]);

        $articleA->tags()->attach([$aActive->id, $aTrashed->id]);
        $articleB->tags()->attach([$bActive->id, $bTrashed->id]);
        $articleC->tags()->attach([$cActive->id, $cTrashed->id]);

        $aTrashed->delete();
        $bTrashed->delete();
        $cTrashed->delete();

        // Default: A=100, C=50, B=20.
        $this->assertEquals(100, $articleA->tag_weight_sum);
        $this->assertEquals(20, $articleB->tag_weight_sum);
        $this->assertEquals(50, $articleC->tag_weight_sum);

        // With trashed: A=105, B=100, C=90.
        $this->assertEquals(105, $articleA->tag_weight_sum_with_trashed);
        $this->assertEquals(100, $articleB->tag_weight_sum_with_trashed);
        $this->assertEquals(90, $articleC->tag_weight_sum_with_trashed);

        // Only trashed: B=80, C=40, A=5 (active weights excluded).
        $this->assertEquals(5, $articleA->tag_weight_sum_only_trashed);
        $this->assertEquals(80, $articleB->tag_weight_sum_only_trashed);
        $this->assertEquals(40, $articleC->tag_weight_sum_only_trashed);

        $this->assertSame(
            ['B', 'C', 'A'],
            ExtArticle::orderByFlowField('tag_weight_sum', 'asc')->pluck('title')->all()
        );
        $this->assertSame(
            ['A', 'C', 'B'],
            ExtArticle::orderByFlowField('tag_weight_sum', 'desc')->pluck('title')->all()
        );

        $this->assertSame(
            ['C', 'B', 'A'],
            ExtArticle::orderByFlowField('tag_weight_sum_with_trashed', 'asc')->pluck('title')->all()
        );
        $this->assertSame(
            ['A', 'B', 'C'],
            ExtArticle::orderByFlowField('tag_weight_sum_with_trashed', 'desc')->pluck('title')->all()
        );

        $this->assertSame(
            ['A', 'C', 'B'],
            ExtArticle::orderByFlowField('tag_weight_sum_only_trashed', 'asc')->pluck('title')->all()
        );
        $this->assertSame(
            ['B', 'C', 'A'],
            ExtArticle::orderByFlowField('tag_weight_sum_only_trashed', 'desc')->pluck('title')->all()
        );
    }

    public function test_cache_read_and_flush_consistency_for_extended_relationships(): void
    {
        $plan = ExtPlan::create(['name' => 'Scale', 'price' => 75]);
        $org = ExtOrg::create(['name' => 'CacheOrg']);
        ExtSubscription::create(['org_id' => $org->id, 'plan_id' => $plan->id]);

        $this->assertNull(FlowFieldCache::get($org, 'plan_price'));
        $this->assertNull(FlowFieldCache::get($org, 'plan_price_sum'));

        $this->assertSame(75, $org->plan_price);
        $this->assertEquals(75, $org->plan_price_sum);

        $this->assertSame(75, FlowFieldCache::get($org, 'plan_price'));
        $this->assertEquals(75, FlowFieldCache::get($org, 'plan_price_sum'));

        $org->flushFlowFields('plan_price');
        $this->assertNull(FlowFieldCache::get($org, 'plan_price'));
        $this->assertEquals(75, FlowFieldCache::get($org, 'plan_price_sum'));

        $org->flushFlowFields();
        $this->assertNull(FlowFieldCache::get($org, 'plan_price_sum'));

        $article = ExtArticle::create(['title' => 'Cached Article']);
        $tag = ExtTag::create(['name' => 'cache', 'weight' => 42]);
        $article->tags()->attach([$tag->id]);

        $this->assertNull(FlowFieldCache::get($article, 'tag_weight_sum'));
        $this->assertNull(FlowFieldCache::get($tag, 'article_count'));

        $this->assertEquals(42, $article->tag_weight_sum);
        $this->assertSame(1, $tag->article_count);

        $this->assertEquals(42, FlowFieldCache::get($article, 'tag_weight_sum'));
        $this->assertSame(1, FlowFieldCache::get($tag, 'article_count'));

        $article->flushFlowFields('tag_weight_sum');
        $tag->flushFlowFields('article_count');

        $this->assertNull(FlowFieldCache::get($article, 'tag_weight_sum'));
        $this->assertNull(FlowFieldCache::get($tag, 'article_count'));

        // Recomputing after flush repopulates the cache with fresh values.
        $article->calcFlowFields('tag_weight_sum');
        $tag->calcFlowFields('article_count');

        $this->assertEquals(42, FlowFieldCache::get($article, 'tag_weight_sum'));
        $this->assertSame(1, FlowFieldCache::get($tag, 'article_count'));
    }

    public function test_morph_one_calculate_batch_of_many_order_by_and_soft_deletes(): void
    {
        $article1 = ExtArticle::create(['title' => 'Article Low']);
        $article2 = ExtArticle::create(['title' => 'Article High']);
        $articleEmpty = ExtArticle::create(['title' => 'Article Empty']);
        $video1 = ExtVideo::create(['title' => 'Video Same ID']);

        // Identical parent IDs verify morph_type isolation on morphOne.
        $this->assertSame(1, $article1->id);
        $this->assertSame(1, $video1->id);

        ExtCover::create(['coverable_type' => ExtArticle::class, 'coverable_id' => $article1->id, 'label' => 'Art1 Active', 'score' => 20]);
        $trashed = ExtCover::create(['coverable_type' => ExtArticle::class, 'coverable_id' => $article1->id, 'label' => 'Art1 Trashed', 'score' => 95]);
        $trashed->delete();
        ExtCover::create(['coverable_type' => ExtArticle::class, 'coverable_id' => $article2->id, 'label' => 'Art2 Active', 'score' => 60]);
        ExtCover::create(['coverable_type' => ExtVideo::class, 'coverable_id' => $video1->id, 'label' => 'Vid1 Active', 'score' => 500]);

        $defs = ExtArticle::getFlowFieldDefinitions();
        $this->assertEquals(20, FlowFieldCalculator::calculate($article1, $defs['cover_score_sum']));
        $this->assertSame('Art1 Active', FlowFieldCalculator::calculate($article1, $defs['cover_label']));
        $this->assertSame('Art1 Trashed', FlowFieldCalculator::calculate($article1, $defs['cover_label_with_trashed']));
        $this->assertSame('Art1 Trashed', FlowFieldCalculator::calculate($article1, $defs['cover_label_only_trashed']));
        $this->assertSame('Vid1 Active', FlowFieldCalculator::calculate($video1, ExtVideo::getFlowFieldDefinitions()['cover_label']));
        $this->assertEquals(500, $video1->cover_score_sum);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $many = FlowFieldCalculator::calculateMany($article1, [
            'cover_score_sum' => $defs['cover_score_sum'],
            'cover_count' => $defs['cover_count'],
            'has_cover' => $defs['has_cover'],
        ]);
        $manyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $manyQueries);
        $this->assertEquals(20, $many['cover_score_sum']);
        $this->assertSame(1, $many['cover_count']);
        $this->assertTrue($many['has_cover']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = FlowFieldCalculator::calculateBatch([$article1, $article2, $articleEmpty], [
            'cover_score_sum' => $defs['cover_score_sum'],
            'cover_count' => $defs['cover_count'],
            'has_cover' => $defs['has_cover'],
        ]);
        $batchQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $batchQueries);
        $this->assertEquals(20, $batch[(string) $article1->id]['cover_score_sum']);
        $this->assertEquals(60, $batch[(string) $article2->id]['cover_score_sum']);
        $this->assertEquals(0, $batch[(string) $articleEmpty->id]['cover_score_sum']);
        $this->assertFalse($batch[(string) $articleEmpty->id]['has_cover']);

        foreach (['subquery', 'join'] as $strategy) {
            config(['flowfield.order_by_strategy' => $strategy]);
            $this->assertSame(
                ['Article High', 'Article Low', 'Article Empty'],
                ExtArticle::orderByFlowField('cover_score_sum', 'desc')->pluck('title')->all()
            );
            $this->assertSame(
                ['Article Empty', 'Article Low', 'Article High'],
                ExtArticle::orderByFlowField('cover_score_sum', 'asc')->pluck('title')->all()
            );
        }
    }

    public function test_belongs_to_calculate_many_and_batch_fallback(): void
    {
        $starter = ExtPlan::create(['name' => 'Starter', 'price' => 25]);
        $pro = ExtPlan::create(['name' => 'Pro', 'price' => 99]);
        $org = ExtOrg::create(['name' => 'Acme']);

        $sub1 = ExtSubscription::create(['org_id' => $org->id, 'plan_id' => $starter->id]);
        $sub2 = ExtSubscription::create(['org_id' => $org->id, 'plan_id' => $pro->id]);

        $defs = ExtSubscription::getFlowFieldDefinitions();
        $this->assertEquals(25, FlowFieldCalculator::calculate($sub1, $defs['plan_price_sum']));
        $this->assertSame('Starter', FlowFieldCalculator::calculate($sub1, $defs['plan_name']));
        $this->assertTrue(FlowFieldCalculator::calculate($sub1, $defs['has_plan']));

        $many = FlowFieldCalculator::calculateMany($sub2, [
            'plan_price_sum' => $defs['plan_price_sum'],
            'plan_count' => $defs['plan_count'],
            'has_plan' => $defs['has_plan'],
        ]);
        $this->assertEquals(99, $many['plan_price_sum']);
        $this->assertSame(1, $many['plan_count']);
        $this->assertTrue($many['has_plan']);

        $batch = FlowFieldCalculator::calculateBatch([$sub1, $sub2], [
            'plan_price_sum' => $defs['plan_price_sum'],
            'plan_name' => $defs['plan_name'],
        ]);
        $this->assertEquals(25, $batch[(string) $sub1->id]['plan_price_sum']);
        $this->assertSame('Starter', $batch[(string) $sub1->id]['plan_name']);
        $this->assertEquals(99, $batch[(string) $sub2->id]['plan_price_sum']);
        $this->assertSame('Pro', $batch[(string) $sub2->id]['plan_name']);
    }

    public function test_morph_to_calculate_batch_fallback_and_rejections(): void
    {
        $article = ExtArticle::create(['title' => 'Target Article']);
        $video = ExtVideo::create(['title' => 'Target Video']);

        $artCover = ExtCover::create(['coverable_type' => ExtArticle::class, 'coverable_id' => $article->id, 'label' => 'Art', 'score' => 10]);
        $vidCover = ExtCover::create(['coverable_type' => ExtVideo::class, 'coverable_id' => $video->id, 'label' => 'Vid', 'score' => 20]);

        $defs = ExtCover::getFlowFieldDefinitions();
        $this->assertSame('Target Article', FlowFieldCalculator::calculate($artCover, $defs['target_title']));
        $this->assertSame('Target Video', FlowFieldCalculator::calculate($vidCover, $defs['target_title']));
        $this->assertTrue(FlowFieldCalculator::calculate($artCover, $defs['has_target']));

        $many = FlowFieldCalculator::calculateMany($artCover, [
            'target_count' => $defs['target_count'],
            'has_target' => $defs['has_target'],
        ]);
        $this->assertSame(1, $many['target_count']);
        $this->assertTrue($many['has_target']);

        $batch = FlowFieldCalculator::calculateBatch([$artCover, $vidCover], [
            'target_title' => $defs['target_title'],
            'has_target' => $defs['has_target'],
        ]);
        $this->assertSame('Target Article', $batch[(string) $artCover->id]['target_title']);
        $this->assertSame('Target Video', $batch[(string) $vidCover->id]['target_title']);
        $this->assertTrue($batch[(string) $artCover->id]['has_target']);
        $this->assertTrue($batch[(string) $vidCover->id]['has_target']);

        $orderException = false;
        try {
            ExtCover::orderByFlowField('target_count')->get();
        } catch (InvalidArgumentException) {
            $orderException = true;
        }
        $this->assertTrue($orderException, 'orderByFlowField must reject MorphTo relations');

        $ofManyDef = new FlowFieldDefinition('bad_morph_to', 'lookup', 'coverable', 'title', [], 0, null, false, 'latest');
        $ofManyException = false;
        try {
            FlowFieldCalculator::calculate($artCover, $ofManyDef);
        } catch (InvalidArgumentException) {
            $ofManyException = true;
        }
        $this->assertTrue($ofManyException, 'ofMany must reject MorphTo relations');
    }

    private function extractSelectClause(string $sql): string
    {
        if (preg_match('/^\s*select\s+(.*?)\s+from\s+/is', $sql, $matches) === 1) {
            return $matches[1];
        }

        $this->fail("Unable to extract SELECT clause from SQL: {$sql}");
    }
}

class ExtPlan extends Model
{
    use SoftDeletes;

    protected $table = 'ext_plans';

    protected $guarded = [];
}

class ExtSubscription extends Model
{
    use HasFlowFields;
    use SoftDeletes;

    protected $table = 'ext_subscriptions';

    protected $guarded = [];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ExtPlan::class, 'plan_id');
    }

    #[FlowField(method: 'sum', relation: 'plan', column: 'price')]
    protected function planPriceSum(): void {}

    #[FlowField(method: 'count', relation: 'plan')]
    protected function planCount(): void {}

    #[FlowField(method: 'exists', relation: 'plan')]
    protected function hasPlan(): void {}

    #[FlowField(method: 'lookup', relation: 'plan', column: 'name')]
    protected function planName(): void {}
}

class ExtCover extends Model
{
    use HasFlowFields;
    use SoftDeletes;

    protected $table = 'ext_covers';

    protected $guarded = [];

    public function coverable(): MorphTo
    {
        return $this->morphTo();
    }

    #[FlowField(method: 'lookup', relation: 'coverable', column: 'title')]
    protected function targetTitle(): void {}

    #[FlowField(method: 'count', relation: 'coverable')]
    protected function targetCount(): void {}

    #[FlowField(method: 'exists', relation: 'coverable')]
    protected function hasTarget(): void {}
}

class ExtOrg extends Model
{
    use HasFlowFields;

    protected $table = 'ext_orgs';

    protected $guarded = [];

    public function plan(): HasOneThrough
    {
        return $this->hasOneThrough(ExtPlan::class, ExtSubscription::class, 'org_id', 'id', 'id', 'plan_id');
    }

    public function planWithTrashed(): HasOneThrough
    {
        return $this->hasOneThrough(ExtPlan::class, ExtSubscription::class, 'org_id', 'id', 'id', 'plan_id')
            ->withTrashed();
    }

    public function planOnlyTrashed(): HasOneThrough
    {
        return $this->hasOneThrough(ExtPlan::class, ExtSubscription::class, 'org_id', 'id', 'id', 'plan_id')
            ->onlyTrashed();
    }

    #[FlowField(method: 'lookup', relation: 'plan', column: 'price')]
    protected function planPrice(): void {}

    #[FlowField(method: 'sum', relation: 'plan', column: 'price')]
    protected function planPriceSum(): void {}

    #[FlowField(method: 'count', relation: 'plan', column: 'ext_plans.id')]
    protected function planCount(): void {}

    #[FlowField(method: 'exists', relation: 'plan')]
    protected function hasPlan(): void {}

    #[FlowField(method: 'lookup', relation: 'planWithTrashed', column: 'price')]
    protected function planPriceWithTrashed(): void {}

    #[FlowField(method: 'lookup', relation: 'planOnlyTrashed', column: 'price')]
    protected function planPriceOnlyTrashed(): void {}

    #[FlowField(method: 'sum', relation: 'planWithTrashed', column: 'price')]
    protected function planPriceSumWithTrashed(): void {}

    #[FlowField(method: 'sum', relation: 'planOnlyTrashed', column: 'price')]
    protected function planPriceSumOnlyTrashed(): void {}
}

class ExtArticle extends Model
{
    use HasFlowFields;

    protected $table = 'ext_articles';

    protected $guarded = [];

    public function tags(): MorphToMany
    {
        return $this->morphToMany(ExtTag::class, 'taggable', 'ext_taggables', 'taggable_id', 'tag_id');
    }

    public function tagsWithTrashed(): MorphToMany
    {
        return $this->morphToMany(ExtTag::class, 'taggable', 'ext_taggables', 'taggable_id', 'tag_id')
            ->withTrashed();
    }

    public function tagsOnlyTrashed(): MorphToMany
    {
        return $this->morphToMany(ExtTag::class, 'taggable', 'ext_taggables', 'taggable_id', 'tag_id')
            ->onlyTrashed();
    }

    public function cover(): MorphOne
    {
        return $this->morphOne(ExtCover::class, 'coverable');
    }

    public function coverWithTrashed(): MorphOne
    {
        return $this->morphOne(ExtCover::class, 'coverable')->withTrashed();
    }

    public function coverOnlyTrashed(): MorphOne
    {
        return $this->morphOne(ExtCover::class, 'coverable')->onlyTrashed();
    }

    #[FlowField(method: 'sum', relation: 'tags', column: 'weight')]
    protected function tagWeightSum(): void {}

    #[FlowField(method: 'count', relation: 'tags', column: 'ext_tags.id')]
    protected function tagCount(): void {}

    #[FlowField(method: 'exists', relation: 'tags')]
    protected function hasTags(): void {}

    #[FlowField(method: 'sum', relation: 'tagsWithTrashed', column: 'weight')]
    protected function tagWeightSumWithTrashed(): void {}

    #[FlowField(method: 'sum', relation: 'tagsOnlyTrashed', column: 'weight')]
    protected function tagWeightSumOnlyTrashed(): void {}

    #[FlowField(method: 'sum', relation: 'cover', column: 'score')]
    protected function coverScoreSum(): void {}

    #[FlowField(method: 'count', relation: 'cover')]
    protected function coverCount(): void {}

    #[FlowField(method: 'exists', relation: 'cover')]
    protected function hasCover(): void {}

    #[FlowField(method: 'lookup', relation: 'cover', column: 'label', ofMany: 'latest')]
    protected function coverLabel(): void {}

    #[FlowField(method: 'lookup', relation: 'coverWithTrashed', column: 'label', ofMany: 'latest')]
    protected function coverLabelWithTrashed(): void {}

    #[FlowField(method: 'lookup', relation: 'coverOnlyTrashed', column: 'label', ofMany: 'latest')]
    protected function coverLabelOnlyTrashed(): void {}
}

class ExtVideo extends Model
{
    use HasFlowFields;

    protected $table = 'ext_videos';

    protected $guarded = [];

    public function tags(): MorphToMany
    {
        return $this->morphToMany(ExtTag::class, 'taggable', 'ext_taggables', 'taggable_id', 'tag_id');
    }

    public function cover(): MorphOne
    {
        return $this->morphOne(ExtCover::class, 'coverable');
    }

    #[FlowField(method: 'sum', relation: 'tags', column: 'weight')]
    protected function tagWeightSum(): void {}

    #[FlowField(method: 'count', relation: 'tags', column: 'ext_tags.id')]
    protected function tagCount(): void {}

    #[FlowField(method: 'exists', relation: 'tags')]
    protected function hasTags(): void {}

    #[FlowField(method: 'sum', relation: 'cover', column: 'score')]
    protected function coverScoreSum(): void {}

    #[FlowField(method: 'lookup', relation: 'cover', column: 'label', ofMany: 'latest')]
    protected function coverLabel(): void {}
}

class ExtTag extends Model
{
    use HasFlowFields;
    use SoftDeletes;

    protected $table = 'ext_tags';

    protected $guarded = [];

    public function articles(): MorphToMany
    {
        return $this->morphedByMany(ExtArticle::class, 'taggable', 'ext_taggables', 'tag_id', 'taggable_id');
    }

    public function videos(): MorphToMany
    {
        return $this->morphedByMany(ExtVideo::class, 'taggable', 'ext_taggables', 'tag_id', 'taggable_id');
    }

    #[FlowField(method: 'count', relation: 'articles', column: 'ext_articles.id')]
    protected function articleCount(): void {}

    #[FlowField(method: 'exists', relation: 'articles')]
    protected function hasArticles(): void {}

    #[FlowField(method: 'count', relation: 'videos', column: 'ext_videos.id')]
    protected function videoCount(): void {}

    #[FlowField(method: 'exists', relation: 'videos')]
    protected function hasVideos(): void {}
}
