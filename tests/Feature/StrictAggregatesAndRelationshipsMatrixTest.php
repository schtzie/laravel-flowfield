<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Support\FlowFieldDefinition;
use Schtzie\FlowField\Tests\TestCase;

class StrictAggregatesAndRelationshipsMatrixTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FlowFieldCache::resetMemoizedState();

        Schema::create('sm_owners', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('tier_id')->nullable();
            $table->timestamps();
        });

        Schema::create('sm_tiers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('fee');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sm_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('sm_owners');
            $table->integer('amount')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sm_badges', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('points')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sm_owner_badge', function (Blueprint $table): void {
            $table->foreignId('owner_id')->constrained('sm_owners');
            $table->foreignId('badge_id')->constrained('sm_badges');
        });

        Schema::create('sm_books', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('sm_podcasts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('sm_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('noteable_type')->nullable();
            $table->unsignedBigInteger('noteable_id')->nullable();
            $table->integer('score')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sm_badgeables', function (Blueprint $table): void {
            $table->foreignId('badge_id')->constrained('sm_badges');
            $table->unsignedBigInteger('badgeable_id');
            $table->string('badgeable_type');
        });

        Schema::create('sm_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('sm_owners');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sm_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('sm_groups');
            $table->integer('score')->nullable();
            $table->string('role')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Relation::morphMap([], false);
        FlowFieldCache::resetMemoizedState();

        parent::tearDown();
    }

    public function test_all_aggregates_handle_empty_all_null_and_negative_duplicate_rows_strictly(): void
    {
        $mixed = SmOwner::create(['name' => 'Mixed']);
        $allNull = SmOwner::create(['name' => 'AllNull']);
        $empty = SmOwner::create(['name' => 'Empty']);

        // Mixed rows: [-20, -20, 0, 50, 50, null] plus one soft-deleted 999 row that must be excluded.
        SmItem::create(['owner_id' => $mixed->id, 'amount' => -20, 'status' => 'adj']);
        SmItem::create(['owner_id' => $mixed->id, 'amount' => -20, 'status' => 'adj']);
        SmItem::create(['owner_id' => $mixed->id, 'amount' => 0, 'status' => 'zero']);
        SmItem::create(['owner_id' => $mixed->id, 'amount' => 50, 'status' => 'paid']);
        SmItem::create(['owner_id' => $mixed->id, 'amount' => 50, 'status' => 'paid']);
        SmItem::create(['owner_id' => $mixed->id, 'amount' => null, 'status' => null]);
        SmItem::create(['owner_id' => $mixed->id, 'amount' => 999, 'status' => 'trashed'])->delete();

        SmItem::create(['owner_id' => $allNull->id, 'amount' => null, 'status' => null]);
        SmItem::create(['owner_id' => $allNull->id, 'amount' => null, 'status' => null]);

        $defs = SmOwner::getFlowFieldDefinitions();
        $aggDefs = [
            'sum_amount' => $defs['sum_amount'],
            'sum_distinct_amount' => $defs['sum_distinct_amount'],
            'count_all' => $defs['count_all'],
            'count_amount' => $defs['count_amount'],
            'count_distinct_amount' => $defs['count_distinct_amount'],
            'avg_amount' => $defs['avg_amount'],
            'average_amount' => $defs['average_amount'],
            'avg_distinct_amount' => $defs['avg_distinct_amount'],
            'average_distinct_amount' => $defs['average_distinct_amount'],
            'min_amount' => $defs['min_amount'],
            'max_amount' => $defs['max_amount'],
            'has_items' => $defs['has_items'],
            'has_no_items' => $defs['has_no_items'],
        ];

        $assertMatrix = function (array $row, string $label): void {
            if ($label === 'mixed') {
                // Non-null values: [-20, -20, 0, 50, 50] -> sum=60, distinct sum=30, avg=12, distinct avg=10.
                $this->assertEquals(60, $row['sum_amount']);
                $this->assertEquals(30, $row['sum_distinct_amount']);
                $this->assertSame(6, $row['count_all']);
                $this->assertSame(5, $row['count_amount']);
                $this->assertSame(3, $row['count_distinct_amount']);
                $this->assertEqualsWithDelta(12.0, (float) $row['avg_amount'], 0.001);
                $this->assertEqualsWithDelta(12.0, (float) $row['average_amount'], 0.001);
                $this->assertEqualsWithDelta(10.0, (float) $row['avg_distinct_amount'], 0.001);
                $this->assertEqualsWithDelta(10.0, (float) $row['average_distinct_amount'], 0.001);
                $this->assertEquals(-20, $row['min_amount']);
                $this->assertEquals(50, $row['max_amount']);
                $this->assertTrue($row['has_items']);
                $this->assertFalse($row['has_no_items']);

                return;
            }

            if ($label === 'all_null') {
                $this->assertEquals(0, $row['sum_amount']);
                $this->assertEquals(0, $row['sum_distinct_amount']);
                $this->assertSame(2, $row['count_all']);
                $this->assertSame(0, $row['count_amount']);
                $this->assertSame(0, $row['count_distinct_amount']);
                $this->assertNull($row['avg_amount']);
                $this->assertNull($row['average_amount']);
                $this->assertNull($row['avg_distinct_amount']);
                $this->assertNull($row['average_distinct_amount']);
                $this->assertNull($row['min_amount']);
                $this->assertNull($row['max_amount']);
                $this->assertTrue($row['has_items']);
                $this->assertFalse($row['has_no_items']);

                return;
            }

            $this->assertEquals(0, $row['sum_amount']);
            $this->assertEquals(0, $row['sum_distinct_amount']);
            $this->assertSame(0, $row['count_all']);
            $this->assertSame(0, $row['count_amount']);
            $this->assertSame(0, $row['count_distinct_amount']);
            $this->assertNull($row['avg_amount']);
            $this->assertNull($row['average_amount']);
            $this->assertNull($row['avg_distinct_amount']);
            $this->assertNull($row['average_distinct_amount']);
            $this->assertNull($row['min_amount']);
            $this->assertNull($row['max_amount']);
            $this->assertFalse($row['has_items']);
            $this->assertTrue($row['has_no_items']);
        };

        // Individual calculate()
        foreach (['mixed' => $mixed, 'all_null' => $allNull, 'empty' => $empty] as $label => $owner) {
            $single = [];
            foreach ($aggDefs as $name => $def) {
                $single[$name] = FlowFieldCalculator::calculate($owner, $def);
            }
            $assertMatrix($single, $label);
        }

        // Coalesced calculateMany() with strict SQL verification
        DB::flushQueryLog();
        DB::enableQueryLog();
        $manyMixed = FlowFieldCalculator::calculateMany($mixed, $aggDefs);
        $manySql = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $manySql);
        $lowerMany = strtolower($manySql[0]['query']);
        $this->assertStringContainsString('sum(distinct ', $lowerMany);
        $this->assertStringContainsString('avg(distinct ', $lowerMany);
        $this->assertStringContainsString('count(distinct ', $lowerMany);

        $assertMatrix($manyMixed, 'mixed');
        $assertMatrix(FlowFieldCalculator::calculateMany($allNull, $aggDefs), 'all_null');
        $assertMatrix(FlowFieldCalculator::calculateMany($empty, $aggDefs), 'empty');

        // Grouped calculateBatch() with strict SQL verification
        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = FlowFieldCalculator::calculateBatch([$mixed, $allNull, $empty], $aggDefs);
        $batchSql = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $batchSql);
        $lowerBatch = strtolower($batchSql[0]['query']);
        $this->assertStringContainsString('sum(distinct ', $lowerBatch);
        $this->assertStringContainsString('avg(distinct ', $lowerBatch);
        $this->assertStringContainsString('count(distinct ', $lowerBatch);

        $assertMatrix($batch[(string) $mixed->id], 'mixed');
        $assertMatrix($batch[(string) $allNull->id], 'all_null');
        $assertMatrix($batch[(string) $empty->id], 'empty');
    }

    public function test_morph_map_aliases_isolate_morph_one_morph_many_morph_to_many_and_morphed_by_many(): void
    {
        $previousMap = Relation::morphMap();
        Relation::morphMap([
            'sm_book' => SmBook::class,
            'sm_podcast' => SmPodcast::class,
        ], false);

        try {
            $book = SmBook::create(['title' => 'Book One']);
            $podcast = SmPodcast::create(['title' => 'Podcast One']);

            $this->assertSame(1, $book->id);
            $this->assertSame(1, $podcast->id);

            SmNote::create(['noteable_type' => 'sm_book', 'noteable_id' => $book->id, 'score' => 10]);
            SmNote::create(['noteable_type' => 'sm_book', 'noteable_id' => $book->id, 'score' => 30]);
            SmNote::create(['noteable_type' => 'sm_podcast', 'noteable_id' => $podcast->id, 'score' => 500]);

            $b1 = SmBadge::create(['name' => 'b1', 'points' => 15]);
            $b2 = SmBadge::create(['name' => 'b2', 'points' => 15]);
            $b3 = SmBadge::create(['name' => 'b3', 'points' => 100]);

            $book->badges()->attach([$b1->id, $b2->id]);
            $podcast->badges()->attach([$b3->id]);

            $bookDefs = SmBook::getFlowFieldDefinitions();
            $podDefs = SmPodcast::getFlowFieldDefinitions();
            $badgeDefs = SmBadge::getFlowFieldDefinitions();

            // MorphOne & MorphMany batch isolation under morphMap
            DB::flushQueryLog();
            DB::enableQueryLog();
            $bookNotesBatch = FlowFieldCalculator::calculateBatch([$book], [
                'notes_sum' => $bookDefs['notes_sum'],
                'notes_count' => $bookDefs['notes_count'],
                'first_note_score' => $bookDefs['first_note_score'],
            ]);
            $bookNotesSql = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertCount(2, $bookNotesSql); // 1 group for morphMany + 1 group for morphOne
            $this->assertEquals(40, $bookNotesBatch[(string) $book->id]['notes_sum']);
            $this->assertSame(2, $bookNotesBatch[(string) $book->id]['notes_count']);
            // Bare morphOne without ofMany/latestOfMany does not apply LIMIT 1 in SQL aggregates (10 + 30 = 40).
            $this->assertEquals(40, $bookNotesBatch[(string) $book->id]['first_note_score']);

            $this->assertEquals(500, FlowFieldCalculator::calculate($podcast, $podDefs['notes_sum']));
            $this->assertEquals(500, FlowFieldCalculator::calculate($podcast, $podDefs['first_note_score']));

            // MorphToMany batch with distinct sum and zero pivot_ leakage
            DB::flushQueryLog();
            DB::enableQueryLog();
            $bookBadgeBatch = FlowFieldCalculator::calculateBatch([$book], [
                'badges_sum' => $bookDefs['badges_sum'],
                'badges_distinct_sum' => $bookDefs['badges_distinct_sum'],
                'badges_count' => $bookDefs['badges_count'],
            ]);
            $bookBadgeSql = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertCount(1, $bookBadgeSql);
            $this->assertStringNotContainsString('pivot_', strtolower($bookBadgeSql[0]['query']));
            $this->assertEquals(30, $bookBadgeBatch[(string) $book->id]['badges_sum']);
            $this->assertEquals(15, $bookBadgeBatch[(string) $book->id]['badges_distinct_sum']);
            $this->assertSame(2, $bookBadgeBatch[(string) $book->id]['badges_count']);

            // MorphedByMany batch with morphMap alias isolation
            DB::flushQueryLog();
            DB::enableQueryLog();
            $badgeBatch = FlowFieldCalculator::calculateBatch([$b1, $b3], [
                'book_count' => $badgeDefs['book_count'],
                'podcast_count' => $badgeDefs['podcast_count'],
            ]);
            $badgeSql = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertCount(2, $badgeSql); // 1 per relation (books vs podcasts)
            foreach ($badgeSql as $entry) {
                $this->assertStringNotContainsString('pivot_', strtolower($entry['query']));
            }
            $this->assertSame(1, $badgeBatch[(string) $b1->id]['book_count']);
            $this->assertSame(0, $badgeBatch[(string) $b1->id]['podcast_count']);
            $this->assertSame(0, $badgeBatch[(string) $b3->id]['book_count']);
            $this->assertSame(1, $badgeBatch[(string) $b3->id]['podcast_count']);
        } finally {
            Relation::morphMap($previousMap, false);
        }
    }

    public function test_belongs_to_and_morph_to_null_and_orphaned_foreign_keys_are_safe(): void
    {
        $nullTierOwner = SmOwner::create(['name' => 'NoTier', 'tier_id' => null]);
        $orphanTierOwner = SmOwner::create(['name' => 'OrphanTier', 'tier_id' => 99999]);
        $nullMorphNote = SmNote::create(['noteable_type' => null, 'noteable_id' => null, 'score' => 1]);

        $ownerDefs = SmOwner::getFlowFieldDefinitions();
        $tierSubset = [
            'tier_fee_sum' => $ownerDefs['tier_fee_sum'],
            'tier_count' => $ownerDefs['tier_count'],
            'has_tier' => $ownerDefs['has_tier'],
            'has_no_tier' => $ownerDefs['has_no_tier'],
            'tier_name' => $ownerDefs['tier_name'],
        ];

        $batch = FlowFieldCalculator::calculateBatch([$nullTierOwner, $orphanTierOwner], $tierSubset);
        foreach ([$nullTierOwner, $orphanTierOwner] as $o) {
            $row = $batch[(string) $o->id];
            $this->assertEquals(0, $row['tier_fee_sum']);
            $this->assertSame(0, $row['tier_count']);
            $this->assertFalse($row['has_tier']);
            $this->assertTrue($row['has_no_tier']);
            $this->assertNull($row['tier_name']);
        }

        $noteDefs = SmNote::getFlowFieldDefinitions();
        $noteMany = FlowFieldCalculator::calculateMany($nullMorphNote, [
            'target_count' => $noteDefs['target_count'],
            'has_target' => $noteDefs['has_target'],
            'has_no_target' => $noteDefs['has_no_target'],
        ]);
        $this->assertSame(0, $noteMany['target_count']);
        $this->assertFalse($noteMany['has_target']);
        $this->assertTrue($noteMany['has_no_target']);
        $this->assertNull(FlowFieldCalculator::calculate($nullMorphNote, $noteDefs['target_title']));

        $this->expectException(InvalidArgumentException::class);
        FlowFieldCalculator::calculate(
            $nullTierOwner,
            new FlowFieldDefinition('bad_bt_of_many', 'lookup', 'tier', 'name', [], 0, null, false, 'latest')
        );
    }

    public function test_cache_sentinel_serves_zero_false_true_and_null_without_extra_queries(): void
    {
        $empty = SmOwner::create(['name' => 'CacheSentinel']);

        // Prime cache for 0, false, true, and null values.
        $this->assertEquals(0, $empty->sum_amount);
        $this->assertFalse($empty->has_items);
        $this->assertTrue($empty->has_no_items);
        $this->assertNull($empty->avg_amount);
        $this->assertNull($empty->min_amount);
        $this->assertNull($empty->max_amount);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertEquals(0, $empty->fresh()->sum_amount);
        $this->assertFalse($empty->fresh()->has_items);
        $this->assertTrue($empty->fresh()->has_no_items);
        $this->assertNull($empty->fresh()->avg_amount);
        $this->assertNull($empty->fresh()->min_amount);
        $this->assertNull($empty->fresh()->max_amount);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Only the 6 fresh() SELECTs on sm_owners; zero FlowField aggregate queries.
        $this->assertCount(6, $queries);
        foreach ($queries as $q) {
            $this->assertStringNotContainsString('sm_items', $q['query']);
        }
    }

    public function test_batch_combines_soft_deletes_new_where_operators_and_distinct_on_through_and_btm(): void
    {
        $o1 = SmOwner::create(['name' => 'O1']);
        $o2 = SmOwner::create(['name' => 'O2']);

        // Filter on HasMany: status not_in ['banned'], amount not_between [100, 200], recorded_at date >= 2026-01-01
        SmItem::create(['owner_id' => $o1->id, 'amount' => 20, 'status' => 'ok', 'recorded_at' => '2026-02-01 10:00:00']);
        SmItem::create(['owner_id' => $o1->id, 'amount' => 20, 'status' => 'ok', 'recorded_at' => '2026-02-02 10:00:00']);
        SmItem::create(['owner_id' => $o1->id, 'amount' => 50, 'status' => 'banned', 'recorded_at' => '2026-02-02 10:00:00']);
        SmItem::create(['owner_id' => $o1->id, 'amount' => 150, 'status' => 'ok', 'recorded_at' => '2026-02-02 10:00:00']);
        SmItem::create(['owner_id' => $o1->id, 'amount' => 80, 'status' => 'ok', 'recorded_at' => '2025-12-31 23:59:59']);
        SmItem::create(['owner_id' => $o1->id, 'amount' => 70, 'status' => 'ok', 'recorded_at' => '2026-03-01 09:00:00'])->delete();

        SmItem::create(['owner_id' => $o2->id, 'amount' => 30, 'status' => 'ok', 'recorded_at' => '2026-01-01 00:00:00']);

        // HasManyThrough + HasOneThrough with soft-deleted intermediate group
        $g1 = SmGroup::create(['owner_id' => $o1->id]);
        $g1Deleted = SmGroup::create(['owner_id' => $o1->id]);
        $g1Deleted->delete();
        $g2 = SmGroup::create(['owner_id' => $o2->id]);

        SmMember::create(['group_id' => $g1->id, 'score' => 10, 'role' => 'dev', 'joined_at' => '2026-02-10 08:00:00']);
        SmMember::create(['group_id' => $g1->id, 'score' => 10, 'role' => 'dev', 'joined_at' => '2026-02-10 12:00:00']);
        SmMember::create(['group_id' => $g1->id, 'score' => 40, 'role' => 'guest', 'joined_at' => '2026-02-10 12:00:00']);
        SmMember::create(['group_id' => $g1Deleted->id, 'score' => 999, 'role' => 'dev', 'joined_at' => '2026-02-10 12:00:00']);
        SmMember::create(['group_id' => $g2->id, 'score' => 25, 'role' => 'dev', 'joined_at' => '2026-02-10 12:00:00']);

        // BelongsToMany with SoftDeletes + duplicate weights
        $b1 = SmBadge::create(['name' => 'b1', 'points' => 15]);
        $b2 = SmBadge::create(['name' => 'b2', 'points' => 15]);
        $bTrashed = SmBadge::create(['name' => 'bTrashed', 'points' => 500]);
        $bTrashed->delete();
        $o1->badges()->attach([$b1->id, $b2->id, $bTrashed->id]);

        $defs = SmOwner::getFlowFieldDefinitions();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = FlowFieldCalculator::calculateBatch([$o1, $o2], [
            'filtered_distinct_sum' => $defs['filtered_distinct_sum'],
            'filtered_count' => $defs['filtered_count'],
            'member_distinct_sum' => $defs['member_distinct_sum'],
            'first_member_score' => $defs['first_member_score'],
            'badge_distinct_sum' => $defs['badge_distinct_sum'],
            'badge_doesnt_exist' => $defs['badge_doesnt_exist'],
        ]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // 4 groups: filtered items (1), through members (1), firstMember HasOneThrough (1), badges BTM (1).
        $this->assertCount(4, $queries);
        foreach ($queries as $q) {
            $this->assertStringNotContainsString('pivot_', strtolower($q['query']));
        }

        // O1 filtered items: only the two active amount=20 rows match -> distinct sum=20, count=2.
        $this->assertEquals(20, $batch[(string) $o1->id]['filtered_distinct_sum']);
        $this->assertSame(2, $batch[(string) $o1->id]['filtered_count']);
        $this->assertEquals(30, $batch[(string) $o2->id]['filtered_distinct_sum']);
        $this->assertSame(1, $batch[(string) $o2->id]['filtered_count']);

        // O1 through members: guest excluded, soft-deleted group excluded, distinct(10,10)=10.
        $this->assertEquals(10, $batch[(string) $o1->id]['member_distinct_sum']);
        // Bare hasOneThrough has no LIMIT 1 or role filter in SQL aggregates: distinct(10, 10, 40) = 50 (soft-deleted 999 excluded).
        $this->assertEquals(50, $batch[(string) $o1->id]['first_member_score']);
        $this->assertEquals(25, $batch[(string) $o2->id]['member_distinct_sum']);
        $this->assertEquals(25, $batch[(string) $o2->id]['first_member_score']);

        // O1 badges: trashed excluded, distinct(15,15)=15; O2 has no badges -> doesnt_exist=true.
        $this->assertEquals(15, $batch[(string) $o1->id]['badge_distinct_sum']);
        $this->assertFalse($batch[(string) $o1->id]['badge_doesnt_exist']);
        $this->assertEquals(0, $batch[(string) $o2->id]['badge_distinct_sum']);
        $this->assertTrue($batch[(string) $o2->id]['badge_doesnt_exist']);
    }

    public function test_custom_global_scope_and_without_global_scope_are_respected(): void
    {
        $owner = SmOwner::create(['name' => 'ScopedOwner']);
        SmItem::create(['owner_id' => $owner->id, 'amount' => 40, 'status' => 'active']);
        SmItem::create(['owner_id' => $owner->id, 'amount' => 900, 'status' => 'archived']);

        $scopedOwner = new class extends SmOwner
        {
            public function activeItems(): HasMany
            {
                return $this->hasMany(SmScopedItem::class, 'owner_id');
            }

            public function allStatusItems(): HasMany
            {
                return $this->hasMany(SmScopedItem::class, 'owner_id')->withoutGlobalScope('active_only');
            }

            #[FlowField(method: 'sum', relation: 'activeItems', column: 'amount')]
            protected function activeSum(): void {}

            #[FlowField(method: 'sum', relation: 'allStatusItems', column: 'amount')]
            protected function allStatusSum(): void {}

            #[FlowField(method: 'lookup', relation: 'activeItems', column: 'amount', ofMany: 'latest')]
            protected function latestActiveAmount(): void {}

            #[FlowField(method: 'lookup', relation: 'allStatusItems', column: 'amount', ofMany: 'latest')]
            protected function latestAnyAmount(): void {}
        };

        $model = $scopedOwner::findOrFail($owner->id);
        $defs = $scopedOwner::getFlowFieldDefinitions();

        $this->assertEquals(40, FlowFieldCalculator::calculate($model, $defs['active_sum']));
        $this->assertEquals(940, FlowFieldCalculator::calculate($model, $defs['all_status_sum']));
        $this->assertEquals(40, FlowFieldCalculator::calculate($model, $defs['latest_active_amount']));
        $this->assertEquals(900, FlowFieldCalculator::calculate($model, $defs['latest_any_amount']));

        $batch = FlowFieldCalculator::calculateBatch([$model], $defs);
        $this->assertEquals(40, $batch[(string) $owner->id]['active_sum']);
        $this->assertEquals(940, $batch[(string) $owner->id]['all_status_sum']);

        $other = SmOwner::create(['name' => 'OtherScoped']);
        SmItem::create(['owner_id' => $other->id, 'amount' => 100, 'status' => 'active']);
        $this->assertSame(
            ['OtherScoped', 'ScopedOwner'],
            $scopedOwner::orderByFlowField('active_sum', 'desc')->pluck('name')->all()
        );
        $this->assertSame(
            ['ScopedOwner', 'OtherScoped'],
            $scopedOwner::orderByFlowField('all_status_sum', 'desc')->pluck('name')->all()
        );
    }

    public function test_morph_many_respects_soft_deletes_default_with_trashed_and_only_trashed(): void
    {
        $book = SmBook::create(['title' => 'SoftNote Book']);
        SmNote::create(['noteable_type' => SmBook::class, 'noteable_id' => $book->id, 'score' => 15]);
        SmNote::create(['noteable_type' => SmBook::class, 'noteable_id' => $book->id, 'score' => 85])->delete();

        $bookWithScopes = new class extends SmBook
        {
            public function notesWithTrashed(): MorphMany
            {
                return $this->morphMany(SmNote::class, 'noteable', null, null, 'id')->withTrashed();
            }

            public function notesOnlyTrashed(): MorphMany
            {
                return $this->morphMany(SmNote::class, 'noteable', null, null, 'id')->onlyTrashed();
            }

            public function getMorphClass()
            {
                return SmBook::class;
            }

            #[FlowField(method: 'sum', relation: 'notesWithTrashed', column: 'score')]
            protected function notesSumWithTrashed(): void {}

            #[FlowField(method: 'sum', relation: 'notesOnlyTrashed', column: 'score')]
            protected function notesSumOnlyTrashed(): void {}
        };

        $record = $bookWithScopes::findOrFail($book->id);
        $defs = $bookWithScopes::getFlowFieldDefinitions();

        $this->assertEquals(15, FlowFieldCalculator::calculate($record, $defs['notes_sum']));
        $this->assertEquals(100, FlowFieldCalculator::calculate($record, $defs['notes_sum_with_trashed']));
        $this->assertEquals(85, FlowFieldCalculator::calculate($record, $defs['notes_sum_only_trashed']));
    }

    public function test_multi_hop_stops_cleanly_when_intermediate_parent_is_soft_deleted(): void
    {
        $owner = SmOwner::create(['name' => 'MultiHopSdOwner']);
        $group = SmGroup::create(['owner_id' => $owner->id]);

        $ownerWithTotal = new class extends SmOwner
        {
            public function members(): HasManyThrough
            {
                return $this->hasManyThrough(SmMember::class, SmGroup::class, 'owner_id', 'group_id');
            }

            #[FlowField(method: 'sum', relation: 'members', column: 'score')]
            protected function memberScoreSum(): void {}
        };

        $groupWithInvalidation = new class extends SmGroup
        {
            use HasFlowFields;
            use InvalidatesFlowFields;

            protected array $flowFieldTargets = [
                SmOwner::class => 'owner_id',
            ];

            public function members(): HasMany
            {
                return $this->hasMany(SmMember::class, 'group_id');
            }

            #[FlowField(method: 'sum', relation: 'members', column: 'score')]
            protected function groupScoreSum(): void {}
        };

        $memberModel = new class($groupWithInvalidation::class) extends SmMember
        {
            use InvalidatesFlowFields;

            public static string $targetGroupClass;

            protected array $flowFieldTargets = [];

            public function __construct(string $targetGroupClass = '', array $attributes = [])
            {
                if ($targetGroupClass !== '') {
                    self::$targetGroupClass = $targetGroupClass;
                }
                $this->flowFieldTargets = [self::$targetGroupClass => 'group_id'];
                parent::__construct($attributes);
            }
        };

        $ownerRecord = SmOwner::findOrFail($owner->id);
        $ownerKey = FlowFieldCache::buildKey($ownerRecord, 'count_all');
        $groupRecord = $groupWithInvalidation::findOrFail($group->id);
        $groupKey = FlowFieldCache::buildKey($groupRecord, 'group_score_sum');

        $this->assertEquals(0, $groupRecord->group_score_sum);
        FlowFieldCache::put($ownerRecord, 'count_all', 50, null);
        $this->assertEquals(50, FlowFieldCache::get($ownerRecord, 'count_all'));

        // Soft-delete intermediate group; adding a child invalidates both group and ancestor owner via pointer-only SoftDeletingScope removal without warming the trashed group.
        config(['flowfield.auto_warm' => true]);
        $groupRecord->delete();
        $memberModel::create(['group_id' => $group->id, 'score' => 25]);

        $this->assertNull(FlowFieldCache::get($groupRecord, 'group_score_sum'));
        $this->assertNotEmpty($ownerKey);
        $this->assertNotEmpty($groupKey);
        // Ancestor SmOwner was invalidated and re-warmed (50 -> 0) while soft-deleted SmGroup stayed null.
        $this->assertSame(0, FlowFieldCache::get($ownerRecord, 'count_all'));
        $this->assertNotSame($groupKey, FlowFieldCache::buildKey($groupRecord, 'group_score_sum'));
        $this->assertNotSame($ownerKey, FlowFieldCache::buildKey($ownerRecord, 'count_all'));
        config(['flowfield.auto_warm' => false]);
    }

    public function test_belongs_to_and_morph_to_respect_soft_deletes_scopes(): void
    {
        $trashedTier = SmTier::create(['name' => 'Legacy', 'fee' => 77]);
        $trashedTier->delete();
        $owner = SmOwner::create(['name' => 'TierOwner', 'tier_id' => $trashedTier->id]);

        $ownerModel = new class extends SmOwner
        {
            public function tier(): BelongsTo
            {
                return $this->belongsTo(SmTier::class, 'tier_id');
            }

            public function tierWithTrashed(): BelongsTo
            {
                return $this->belongsTo(SmTier::class, 'tier_id')->withTrashed();
            }

            public function tierOnlyTrashed(): BelongsTo
            {
                return $this->belongsTo(SmTier::class, 'tier_id')->onlyTrashed();
            }

            #[FlowField(method: 'lookup', relation: 'tierWithTrashed', column: 'name')]
            protected function tierNameWithTrashed(): void {}

            #[FlowField(method: 'lookup', relation: 'tierOnlyTrashed', column: 'name')]
            protected function tierNameOnlyTrashed(): void {}
        };

        $ownerRecord = $ownerModel::findOrFail($owner->id);
        $oDefs = $ownerModel::getFlowFieldDefinitions();
        $this->assertNull(FlowFieldCalculator::calculate($ownerRecord, $oDefs['tier_name']));
        $this->assertSame('Legacy', FlowFieldCalculator::calculate($ownerRecord, $oDefs['tier_name_with_trashed']));
        $this->assertSame('Legacy', FlowFieldCalculator::calculate($ownerRecord, $oDefs['tier_name_only_trashed']));

        $trashedGroup = SmGroup::create(['owner_id' => $owner->id]);
        $trashedGroup->delete();
        $note = SmNote::create(['noteable_type' => SmGroup::class, 'noteable_id' => $trashedGroup->id, 'score' => 5]);

        $noteModel = new class extends SmNote
        {
            public function noteableWithTrashed(): MorphTo
            {
                return $this->morphTo('noteable')->withTrashed();
            }

            #[FlowField(method: 'exists', relation: 'noteableWithTrashed')]
            protected function hasTargetWithTrashed(): void {}
        };

        $noteRecord = $noteModel::findOrFail($note->id);
        $nDefs = $noteModel::getFlowFieldDefinitions();
        $this->assertFalse(FlowFieldCalculator::calculate($noteRecord, $nDefs['has_target']));
        $this->assertTrue(FlowFieldCalculator::calculate($noteRecord, $nDefs['has_target_with_trashed']));
    }
}

class SmTier extends Model
{
    use SoftDeletes;

    protected $table = 'sm_tiers';

    protected $guarded = [];
}

class SmScopedItem extends Model
{
    protected $table = 'sm_items';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('active_only', function (Builder $builder): void {
            $builder->where('status', 'active');
        });
    }
}

class SmItem extends Model
{
    use SoftDeletes;

    protected $table = 'sm_items';

    protected $guarded = [];
}

class SmGroup extends Model
{
    use SoftDeletes;

    protected $table = 'sm_groups';

    protected $guarded = [];
}

class SmMember extends Model
{
    use SoftDeletes;

    protected $table = 'sm_members';

    protected $guarded = [];
}

class SmOwner extends Model
{
    use HasFlowFields;

    protected $table = 'sm_owners';

    protected $guarded = [];

    public function tier(): BelongsTo
    {
        return $this->belongsTo(SmTier::class, 'tier_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SmItem::class, 'owner_id');
    }

    public function badges(): BelongsToMany
    {
        return $this->belongsToMany(SmBadge::class, 'sm_owner_badge', 'owner_id', 'badge_id');
    }

    public function members(): HasManyThrough
    {
        return $this->hasManyThrough(SmMember::class, SmGroup::class, 'owner_id', 'group_id');
    }

    public function firstMember(): HasOneThrough
    {
        return $this->hasOneThrough(SmMember::class, SmGroup::class, 'owner_id', 'group_id');
    }

    #[FlowField(method: 'sum', relation: 'items', column: 'amount')]
    protected function sumAmount(): void {}

    #[FlowField(method: 'sum', relation: 'items', column: 'amount', distinct: true)]
    protected function sumDistinctAmount(): void {}

    #[FlowField(method: 'count', relation: 'items')]
    protected function countAll(): void {}

    #[FlowField(method: 'count', relation: 'items', column: 'amount')]
    protected function countAmount(): void {}

    #[FlowField(method: 'count', relation: 'items', column: 'amount', distinct: true)]
    protected function countDistinctAmount(): void {}

    #[FlowField(method: 'avg', relation: 'items', column: 'amount')]
    protected function avgAmount(): void {}

    #[FlowField(method: 'average', relation: 'items', column: 'amount')]
    protected function averageAmount(): void {}

    #[FlowField(method: 'avg', relation: 'items', column: 'amount', distinct: true)]
    protected function avgDistinctAmount(): void {}

    #[FlowField(method: 'average', relation: 'items', column: 'amount', distinct: true)]
    protected function averageDistinctAmount(): void {}

    #[FlowField(method: 'min', relation: 'items', column: 'amount')]
    protected function minAmount(): void {}

    #[FlowField(method: 'max', relation: 'items', column: 'amount')]
    protected function maxAmount(): void {}

    #[FlowField(method: 'exists', relation: 'items')]
    protected function hasItems(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'items')]
    protected function hasNoItems(): void {}

    #[FlowField(method: 'sum', relation: 'tier', column: 'fee')]
    protected function tierFeeSum(): void {}

    #[FlowField(method: 'count', relation: 'tier')]
    protected function tierCount(): void {}

    #[FlowField(method: 'exists', relation: 'tier')]
    protected function hasTier(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'tier')]
    protected function hasNoTier(): void {}

    #[FlowField(method: 'lookup', relation: 'tier', column: 'name')]
    protected function tierName(): void {}

    #[FlowField(
        method: 'sum',
        relation: 'items',
        column: 'amount',
        where: [
            'status' => ['not_in', ['banned']],
            'amount' => ['not_between', 100, 200],
            'recorded_at' => ['date', '>=', '2026-01-01'],
        ],
        distinct: true,
    )]
    protected function filteredDistinctSum(): void {}

    #[FlowField(
        method: 'count',
        relation: 'items',
        where: [
            'status' => ['not_in', ['banned']],
            'amount' => ['not_between', 100, 200],
            'recorded_at' => ['date', '>=', '2026-01-01'],
        ],
    )]
    protected function filteredCount(): void {}

    #[FlowField(
        method: 'sum',
        relation: 'members',
        column: 'score',
        where: [
            'role' => ['not_in', ['guest']],
            'joined_at' => ['date', '2026-02-10'],
        ],
        distinct: true,
    )]
    protected function memberDistinctSum(): void {}

    #[FlowField(method: 'sum', relation: 'firstMember', column: 'score', distinct: true)]
    protected function firstMemberScore(): void {}

    #[FlowField(method: 'sum', relation: 'badges', column: 'points', distinct: true)]
    protected function badgeDistinctSum(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'badges')]
    protected function badgeDoesntExist(): void {}
}

class SmBadge extends Model
{
    use HasFlowFields;
    use SoftDeletes;

    protected $table = 'sm_badges';

    protected $guarded = [];

    public function books(): MorphToMany
    {
        return $this->morphedByMany(SmBook::class, 'badgeable', 'sm_badgeables', 'badge_id', 'badgeable_id');
    }

    public function podcasts(): MorphToMany
    {
        return $this->morphedByMany(SmPodcast::class, 'badgeable', 'sm_badgeables', 'badge_id', 'badgeable_id');
    }

    #[FlowField(method: 'count', relation: 'books', column: 'sm_books.id')]
    protected function bookCount(): void {}

    #[FlowField(method: 'count', relation: 'podcasts', column: 'sm_podcasts.id')]
    protected function podcastCount(): void {}
}

class SmBook extends Model
{
    use HasFlowFields;

    protected $table = 'sm_books';

    protected $guarded = [];

    public function notes(): MorphMany
    {
        return $this->morphMany(SmNote::class, 'noteable');
    }

    public function firstNote(): MorphOne
    {
        return $this->morphOne(SmNote::class, 'noteable');
    }

    public function badges(): MorphToMany
    {
        return $this->morphToMany(SmBadge::class, 'badgeable', 'sm_badgeables', 'badgeable_id', 'badge_id');
    }

    #[FlowField(method: 'sum', relation: 'notes', column: 'score')]
    protected function notesSum(): void {}

    #[FlowField(method: 'count', relation: 'notes')]
    protected function notesCount(): void {}

    #[FlowField(method: 'sum', relation: 'firstNote', column: 'score')]
    protected function firstNoteScore(): void {}

    #[FlowField(method: 'sum', relation: 'badges', column: 'points')]
    protected function badgesSum(): void {}

    #[FlowField(method: 'sum', relation: 'badges', column: 'points', distinct: true)]
    protected function badgesDistinctSum(): void {}

    #[FlowField(method: 'count', relation: 'badges', column: 'sm_badges.id')]
    protected function badgesCount(): void {}
}

class SmPodcast extends Model
{
    use HasFlowFields;

    protected $table = 'sm_podcasts';

    protected $guarded = [];

    public function notes(): MorphMany
    {
        return $this->morphMany(SmNote::class, 'noteable');
    }

    public function firstNote(): MorphOne
    {
        return $this->morphOne(SmNote::class, 'noteable');
    }

    public function badges(): MorphToMany
    {
        return $this->morphToMany(SmBadge::class, 'badgeable', 'sm_badgeables', 'badgeable_id', 'badge_id');
    }

    #[FlowField(method: 'sum', relation: 'notes', column: 'score')]
    protected function notesSum(): void {}

    #[FlowField(method: 'sum', relation: 'firstNote', column: 'score')]
    protected function firstNoteScore(): void {}
}

class SmNote extends Model
{
    use HasFlowFields;
    use SoftDeletes;

    protected $table = 'sm_notes';

    protected $guarded = [];

    public function noteable(): MorphTo
    {
        return $this->morphTo();
    }

    #[FlowField(method: 'count', relation: 'noteable')]
    protected function targetCount(): void {}

    #[FlowField(method: 'exists', relation: 'noteable')]
    protected function hasTarget(): void {}

    #[FlowField(method: 'doesnt_exist', relation: 'noteable')]
    protected function hasNoTarget(): void {}

    #[FlowField(method: 'lookup', relation: 'noteable', column: 'title')]
    protected function targetTitle(): void {}
}
