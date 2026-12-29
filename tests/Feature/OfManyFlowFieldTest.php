<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Support\FlowFieldDefinition;
use Schtzie\FlowField\Tests\Fixtures\TestComment;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\Fixtures\TestPost;
use Schtzie\FlowField\Tests\Fixtures\TestVideo;
use Schtzie\FlowField\Tests\TestCase;

/**
 * ofMany FlowField Tests — inline "one of many" selection
 *
 * Covers:
 *   - ofMany: 'latest'  — returns column from the newest entry (by PK)
 *   - ofMany: 'oldest'  — returns column from the oldest entry (by PK)
 *   - ofMany: 'max'     — picks entry with highest column value
 *   - ofMany: 'min'     — picks entry with lowest column value
 *   - ofMany: ['col', 'agg'] — custom aggregate column, different return column
 *   - Returns null when no related records exist
 *   - Value is cached and served from cache on subsequent reads
 *   - Cache is invalidated when related records change
 *   - ofMany + where conditions combined (pick latest invoice)
 *   - Wrong method with ofMany throws InvalidArgumentException
 */
class OfManyFlowFieldTest extends TestCase
{
    protected TestCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = TestCustomer::create(['name' => 'OfMany Corp']);
    }

    // =========================================================================
    // ofMany: 'latest'
    // =========================================================================

    public function test_latest_of_many_returns_column_from_newest_entry(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'credit',
        ]));

        // latest_entry_type_inline: ofMany: 'latest' on the 'type' column
        $this->assertEquals('credit', $this->customer->latest_entry_type_inline);
    }

    public function test_latest_of_many_updates_when_new_entry_added(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));

        $this->assertEquals('invoice', $this->customer->latest_entry_type_inline);

        // Add a newer entry — invalidates cache
        TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'credit',
        ]);

        $fresh = TestCustomer::find($this->customer->id);
        $this->assertEquals('credit', $fresh->latest_entry_type_inline);
    }

    // =========================================================================
    // ofMany: 'oldest'
    // =========================================================================

    public function test_oldest_of_many_returns_column_from_first_entry(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'credit',
        ]));

        // oldest_entry_type: picks first by primary key
        $this->assertEquals('invoice', $this->customer->oldest_entry_type);
    }

    public function test_oldest_does_not_change_when_new_entry_added(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));

        $this->assertEquals('invoice', $this->customer->oldest_entry_type);

        TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 200, 'type' => 'credit',
        ]);

        $fresh = TestCustomer::find($this->customer->id);
        // Oldest is still the first entry — type should remain 'invoice'
        $this->assertEquals('invoice', $fresh->oldest_entry_type);
    }

    // =========================================================================
    // ofMany: 'max'
    // =========================================================================

    public function test_max_of_many_returns_value_of_highest_amount_entry(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 300, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 9999, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'credit',
        ]));

        // largest_entry_amount: ofMany: 'max' on 'amount' → 9999
        $this->assertEquals(9999, (float) $this->customer->largest_entry_amount);
    }

    public function test_max_of_many_updates_when_larger_entry_created(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 500, 'type' => 'invoice',
        ]));

        $this->assertEquals(500, (float) $this->customer->largest_entry_amount);

        TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 10000, 'type' => 'invoice',
        ]);

        $fresh = TestCustomer::find($this->customer->id);
        $this->assertEquals(10000, (float) $fresh->largest_entry_amount);
    }

    // =========================================================================
    // ofMany: 'min'
    // =========================================================================

    public function test_min_of_many_returns_value_of_lowest_amount_entry(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 300, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => -50, 'type' => 'credit',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));

        // smallest_entry_amount: ofMany: 'min' on 'amount' → -50
        $this->assertEquals(-50, (float) $this->customer->smallest_entry_amount);
    }

    // =========================================================================
    // ofMany: ['col', 'agg'] — custom column pair
    // =========================================================================

    public function test_custom_column_pair_picks_by_one_column_returns_another(): void
    {
        // Three entries: two invoices, one credit. The largest by amount is the second invoice.
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 9000, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 50, 'type' => 'credit',
        ]));

        // type_of_largest_entry: ofMany: ['amount', 'max'] → find entry with max amount,
        // then return its 'type' column. Should be 'invoice' (the 9000 entry).
        $this->assertEquals('invoice', $this->customer->type_of_largest_entry);
    }

    public function test_custom_column_pair_with_credit_as_largest(): void
    {
        // Make a credit the entry with the highest amount (absolute value scenario
        // doesn't apply — here credit just happens to have highest amount)
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 99999, 'type' => 'credit',
        ]));

        // type_of_largest_entry picks by max(amount) → 99999 → type = 'credit'
        $this->assertEquals('credit', $this->customer->type_of_largest_entry);
    }

    // =========================================================================
    // Null when no related records exist
    // =========================================================================

    public function test_all_of_many_variants_return_null_with_no_entries(): void
    {
        $this->assertNull($this->customer->latest_entry_type_inline);
        $this->assertNull($this->customer->oldest_entry_type);
        $this->assertNull($this->customer->largest_entry_amount);
        $this->assertNull($this->customer->smallest_entry_amount);
        $this->assertNull($this->customer->type_of_largest_entry);
    }

    // =========================================================================
    // Caching behaviour
    // =========================================================================

    public function test_of_many_value_is_cached_after_first_access(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));

        $this->customer->largest_entry_amount; // prime cache

        $queryCount = 0;
        DB::listen(function () use (&$queryCount) {
            $queryCount++;
        });

        $result = $this->customer->largest_entry_amount;

        $this->assertEquals(100, (float) $result);
        $this->assertEquals(0, $queryCount, 'ofMany value must be served from cache on second access');
    }

    public function test_of_many_cache_is_invalidated_on_create(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));

        $this->customer->largest_entry_amount; // prime cache
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:largest_entry_amount";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));

        // New entry via events — triggers invalidation
        TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 5000, 'type' => 'invoice',
        ]);

        $this->assertNull(Cache::store('array')->get($cacheKey));

        $fresh = TestCustomer::find($this->customer->id);
        $this->assertEquals(5000, (float) $fresh->largest_entry_amount);
    }

    public function test_of_many_cache_is_invalidated_on_update(): void
    {
        $entry = TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));

        $this->customer->largest_entry_amount; // prime cache
        $cacheKey = "flowfield:testing:test_customers:{$this->customer->id}:largest_entry_amount";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));

        $entry->update(['amount' => 9999]);

        $this->assertNull(Cache::store('array')->get($cacheKey));

        $fresh = TestCustomer::find($this->customer->id);
        $this->assertEquals(9999, (float) $fresh->largest_entry_amount);
    }

    // =========================================================================
    // ofMany definition metadata
    // =========================================================================

    public function test_of_many_is_reflected_in_definition(): void
    {
        $definitions = $this->customer->getFlowFieldDefinitions();

        $this->assertEquals('latest', $definitions['latest_entry_type_inline']->ofMany);
        $this->assertEquals('oldest', $definitions['oldest_entry_type']->ofMany);
        $this->assertEquals('max', $definitions['largest_entry_amount']->ofMany);
        $this->assertEquals('min', $definitions['smallest_entry_amount']->ofMany);
        $this->assertEquals(['amount', 'max'], $definitions['type_of_largest_entry']->ofMany);
    }

    public function test_null_of_many_in_definition_for_regular_flowfield(): void
    {
        $definitions = $this->customer->getFlowFieldDefinitions();
        $this->assertNull($definitions['balance']->ofMany);
    }

    public function test_of_many_with_where_selects_latest_matching_record(): void
    {
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 999, 'type' => 'credit',
        ]));

        $definition = new FlowFieldDefinition(
            name: 'latest_invoice_amount',
            method: 'lookup',
            relation: 'entries',
            column: 'amount',
            where: ['type' => 'invoice'],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );

        $this->assertEquals(100, (float) FlowFieldCalculator::calculate($this->customer, $definition));
    }

    public function test_of_many_preserves_base_relation_constraints(): void
    {
        $customerWithConstrained = new class extends TestCustomer
        {
            public function invoiceEntries()
            {
                return $this->hasMany(TestEntry::class, 'customer_id')->where('type', 'invoice');
            }
        };

        $model = $customerWithConstrained::find($this->customer->id);

        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 125, 'type' => 'invoice',
        ]));
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 888, 'type' => 'credit',
        ]));

        $definition = new FlowFieldDefinition(
            name: 'latest_constrained_invoice',
            method: 'lookup',
            relation: 'invoiceEntries',
            column: 'amount',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );

        $this->assertEquals(125, (float) FlowFieldCalculator::calculate($model, $definition));
    }

    public function test_of_many_with_morph_relation_selects_matching_record(): void
    {
        $post = TestPost::create(['title' => 'Morph Post']);
        $video = TestVideo::create(['title' => 'Morph Video']);

        TestComment::withoutEvents(function () use ($post, $video): void {
            TestComment::create([
                'commentable_type' => $post::class,
                'commentable_id' => $post->id,
                'body' => 'First post comment',
                'length' => 10,
            ]);
            TestComment::create([
                'commentable_type' => $post::class,
                'commentable_id' => $post->id,
                'body' => 'Longest post comment',
                'length' => 50,
            ]);
            TestComment::create([
                'commentable_type' => $video::class,
                'commentable_id' => $video->id,
                'body' => 'Video comment should be isolated',
                'length' => 999,
            ]);
        });

        $latest = new FlowFieldDefinition('latest_comment', 'lookup', 'comments', 'body', [], 0, null, false, 'latest');
        $oldest = new FlowFieldDefinition('oldest_comment', 'lookup', 'comments', 'body', [], 0, null, false, 'oldest');
        $max = new FlowFieldDefinition('longest_comment', 'lookup', 'comments', 'body', [], 0, null, false, ['length', 'max']);

        $this->assertSame('Longest post comment', FlowFieldCalculator::calculate($post, $latest));
        $this->assertSame('First post comment', FlowFieldCalculator::calculate($post, $oldest));
        $this->assertSame('Longest post comment', FlowFieldCalculator::calculate($post, $max));

        $filtered = new FlowFieldDefinition('short_latest', 'lookup', 'comments', 'body', ['length' => ['<', 20]], 0, null, false, 'latest');
        $this->assertSame('First post comment', FlowFieldCalculator::calculate($post, $filtered));
    }

    public function test_of_many_with_invalid_tuple_throws_invalid_argument_exception(): void
    {
        $definition = new FlowFieldDefinition(
            name: 'invalid_of_many',
            method: 'lookup',
            relation: 'entries',
            column: 'type',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: ['amount', 'avg'],
        );

        $this->expectException(InvalidArgumentException::class);
        FlowFieldCalculator::calculate($this->customer, $definition);
    }

    public function test_of_many_with_non_lookup_method_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FlowFieldDefinition(
            name: 'invalid_method',
            method: 'sum',
            relation: 'entries',
            column: 'amount',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );
    }

    public function test_of_many_latest_and_oldest_do_not_invalidate_on_created_at_update(): void
    {
        $entry = TestEntry::create([
            'customer_id' => $this->customer->id,
            'amount' => 100,
            'type' => 'invoice',
        ]);

        $this->assertSame('invoice', $this->customer->latest_entry_type_inline);
        $latestKey = FlowFieldCache::buildKey($this->customer, 'latest_entry_type_inline');
        $this->assertSame('invoice', Cache::store('array')->get($latestKey));

        $entry->update(['created_at' => now()->subDay()]);

        $this->assertSame('invoice', Cache::store('array')->get($latestKey));
    }

    public function test_of_many_with_non_has_one_or_many_relation_throws_invalid_argument_exception(): void
    {
        $model = new class extends TestCustomer
        {
            public function selfBelongsTo()
            {
                return $this->belongsTo(TestCustomer::class, 'id');
            }
        };

        $record = $model::find($this->customer->id);

        $definition = new FlowFieldDefinition(
            name: 'bad_relation',
            method: 'lookup',
            relation: 'selfBelongsTo',
            column: 'name',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );

        $this->expectException(InvalidArgumentException::class);
        FlowFieldCalculator::calculate($record, $definition);
    }

    public function test_of_many_with_unknown_string_throws_invalid_argument_exception(): void
    {
        $definition = new FlowFieldDefinition(
            name: 'unknown_of_many',
            method: 'lookup',
            relation: 'entries',
            column: 'type',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: 'median',
        );

        $this->expectException(InvalidArgumentException::class);
        FlowFieldCalculator::calculate($this->customer, $definition);
    }

    public function test_of_many_respects_soft_deletes_default_with_trashed_and_only_trashed(): void
    {
        $active = TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 100, 'type' => 'invoice',
        ]));
        $trashed = TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $this->customer->id, 'amount' => 999, 'type' => 'credit',
        ]));
        TestEntry::withoutEvents(fn () => $trashed->delete());

        $model = new class extends TestCustomer
        {
            public function entriesWithTrashed()
            {
                return $this->hasMany(TestEntry::class, 'customer_id')->withTrashed();
            }

            public function entriesOnlyTrashed()
            {
                return $this->hasMany(TestEntry::class, 'customer_id')->onlyTrashed();
            }
        };

        $record = $model::findOrFail($this->customer->id);

        $defaultDef = new FlowFieldDefinition(
            name: 'latest_active',
            method: 'lookup',
            relation: 'entries',
            column: 'amount',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );
        $withTrashedDef = new FlowFieldDefinition(
            name: 'latest_with_trashed',
            method: 'lookup',
            relation: 'entriesWithTrashed',
            column: 'amount',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );
        $onlyTrashedDef = new FlowFieldDefinition(
            name: 'latest_only_trashed',
            method: 'lookup',
            relation: 'entriesOnlyTrashed',
            column: 'amount',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );
        $withTrashedWhereDef = new FlowFieldDefinition(
            name: 'latest_invoice_with_trashed',
            method: 'lookup',
            relation: 'entriesWithTrashed',
            column: 'amount',
            where: ['type' => 'invoice'],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );

        $this->assertEquals(100, (float) FlowFieldCalculator::calculate($record, $defaultDef));
        $this->assertEquals(999, (float) FlowFieldCalculator::calculate($record, $withTrashedDef));
        $this->assertEquals(999, (float) FlowFieldCalculator::calculate($record, $onlyTrashedDef));
        $this->assertEquals(100, (float) FlowFieldCalculator::calculate($record, $withTrashedWhereDef));

        // When no trashed rows exist, onlyTrashed() must return null
        $other = $model::create(['name' => 'No Trashed']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $other->id, 'amount' => 50, 'type' => 'invoice',
        ]));

        $this->assertNull(FlowFieldCalculator::calculate($other, $onlyTrashedDef));
        $this->assertEquals($active->amount, (float) FlowFieldCalculator::calculate($record, $defaultDef));
    }

    public function test_of_many_morph_respects_soft_deletes_with_trashed_and_only_trashed(): void
    {
        Schema::create('sd_morph_comments', function (Blueprint $table): void {
            $table->id();
            $table->morphs('commentable');
            $table->string('body');
            $table->timestamps();
            $table->softDeletes();
        });

        $commentModel = new class extends Model
        {
            use SoftDeletes;

            protected $table = 'sd_morph_comments';

            protected $guarded = [];
        };

        $post = TestPost::create(['title' => 'SoftDelete Post']);

        $activeId = DB::table('sd_morph_comments')->insertGetId([
            'commentable_type' => TestPost::class,
            'commentable_id' => $post->id,
            'body' => 'Active comment',
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => null,
        ]);
        DB::table('sd_morph_comments')->insert([
            'commentable_type' => TestPost::class,
            'commentable_id' => $post->id,
            'body' => 'Trashed comment',
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => now(),
        ]);

        $postModel = new class($commentModel::class) extends TestPost
        {
            public static string $commentClass;

            public function __construct(string $commentClass = '', array $attributes = [])
            {
                if ($commentClass !== '') {
                    self::$commentClass = $commentClass;
                }

                parent::__construct($attributes);
            }

            public function sdComments()
            {
                return $this->morphMany(self::$commentClass, 'commentable', null, null, 'id');
            }

            public function sdCommentsWithTrashed()
            {
                return $this->morphMany(self::$commentClass, 'commentable', null, null, 'id')->withTrashed();
            }

            public function sdCommentsOnlyTrashed()
            {
                return $this->morphMany(self::$commentClass, 'commentable', null, null, 'id')->onlyTrashed();
            }

            public function getMorphClass()
            {
                return TestPost::class;
            }
        };

        $record = $postModel::findOrFail($post->id);

        $makeDef = fn (string $rel) => new FlowFieldDefinition(
            name: "latest_{$rel}",
            method: 'lookup',
            relation: $rel,
            column: 'body',
            where: [],
            ttl: 0,
            cacheKey: null,
            ofMany: 'latest',
        );

        $this->assertGreaterThan(0, $activeId);
        $this->assertSame('Active comment', FlowFieldCalculator::calculate($record, $makeDef('sdComments')));
        $this->assertSame('Trashed comment', FlowFieldCalculator::calculate($record, $makeDef('sdCommentsWithTrashed')));
        $this->assertSame('Trashed comment', FlowFieldCalculator::calculate($record, $makeDef('sdCommentsOnlyTrashed')));
    }
}
