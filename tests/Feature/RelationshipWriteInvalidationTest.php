<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Tests\TestCase;

class RelationshipWriteInvalidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('rwi_parents', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rwi_children', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('rwi_parents');
            $table->string('code')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->integer('qty')->default(0);
            $table->timestamps();
        });

        Schema::create('rwi_posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('rwi_videos', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('rwi_notes', function (Blueprint $table): void {
            $table->id();
            $table->nullableMorphs('noteable');
            $table->string('body');
            $table->timestamps();
        });

        Schema::create('rwi_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rwi_parent_role', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->constrained('rwi_parents');
            $table->foreignId('role_id')->constrained('rwi_roles');
            $table->integer('weight')->default(1);
            $table->timestamps();
        });

        Schema::create('rwi_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rwi_taggables', function (Blueprint $table): void {
            $table->foreignId('tag_id')->constrained('rwi_tags');
            $table->morphs('taggable');
            $table->integer('score')->default(1);
            $table->timestamps();
        });
    }

    public function test_has_many_save_create_and_many_variants_invalidate_parent(): void
    {
        $parent = RwiParent::create(['name' => 'A']);
        $this->assertEquals(0, (float) $parent->total_amount);

        $parent->children()->save(new RwiChild(['code' => 'c1', 'amount' => 10, 'qty' => 1]));
        $this->assertEquals(10, (float) $parent->total_amount);

        $parent->children()->saveMany([
            new RwiChild(['code' => 'c2', 'amount' => 20, 'qty' => 1]),
            new RwiChild(['code' => 'c3', 'amount' => 30, 'qty' => 1]),
        ]);
        $this->assertEquals(60, (float) $parent->total_amount);

        $parent->children()->create(['code' => 'c4', 'amount' => 40, 'qty' => 1]);
        $this->assertEquals(100, (float) $parent->total_amount);

        $parent->children()->createMany([
            ['code' => 'c5', 'amount' => 50, 'qty' => 1],
            ['code' => 'c6', 'amount' => 60, 'qty' => 1],
        ]);
        $this->assertEquals(210, (float) $parent->total_amount);
        $this->assertSame(6, $parent->child_count);
    }

    public function test_first_or_create_update_or_create_increment_or_create_and_push_invalidate_parent(): void
    {
        $parent = RwiParent::create(['name' => 'Upserts']);
        $this->assertEquals(0, (float) $parent->total_amount);

        $child = $parent->children()->firstOrCreate(['code' => 'k1'], ['amount' => 25, 'qty' => 1]);
        $this->assertEquals(25, (float) $parent->total_amount);

        $parent->children()->updateOrCreate(['code' => 'k1'], ['amount' => 40]);
        $this->assertEquals(40, (float) $parent->total_amount);

        if (method_exists(HasOneOrMany::class, 'incrementOrCreate')) {
            $parent->children()->incrementOrCreate(['code' => 'k1'], 'qty', 1, 2);
            $this->assertEquals(3, $parent->total_qty);
        }

        $parent->load('children');
        $parent->children->first()->amount = 75;
        $parent->push();
        $this->assertEquals(75, (float) $parent->total_amount);
    }

    public function test_instance_increment_decrement_and_each_invalidate_while_query_builder_bypasses(): void
    {
        $parent = RwiParent::create(['name' => 'Counters']);
        $child = $parent->children()->create(['code' => 'cnt', 'amount' => 100, 'qty' => 10]);

        $this->assertEquals(100, (float) $parent->total_amount);
        $this->assertEquals(10, $parent->total_qty);

        $child->increment('amount', 25);
        $this->assertEquals(125, (float) $parent->total_amount);

        $child->decrement('amount', 5);
        $this->assertEquals(120, (float) $parent->total_amount);

        if (method_exists(Model::class, 'incrementEach')) {
            $child->incrementEach(['amount' => 10, 'qty' => 5]);
            $this->assertEquals(130, (float) $parent->total_amount);
            $this->assertEquals(15, $parent->total_qty);

            $child->decrementEach(['amount' => 30, 'qty' => 4]);
            $this->assertEquals(100, (float) $parent->total_amount);
            $this->assertEquals(11, $parent->total_qty);

            $expectedBeforeBulk = 100.0;
        } else {
            // Older Laravel releases without Model::incrementEach() forward to the query builder without events.
            $expectedBeforeBulk = 120.0;
        }

        // Query-builder increment() bypasses model events until recorded manually.
        RwiChild::query()->whereKey($child->id)->increment('amount', 50);
        $this->assertEquals($expectedBeforeBulk, (float) Cache::store('array')->get(FlowFieldCache::buildKey($parent, 'total_amount')));

        FlowFieldBatch::defer(function () use ($parent): void {
            FlowFieldBatch::record(RwiParent::class, $parent->id);
        });
        $this->assertEquals($expectedBeforeBulk + 50.0, (float) $parent->fresh()->total_amount);
    }

    public function test_belongs_to_associate_and_dissociate_invalidate_old_and_new_parents(): void
    {
        $parentA = RwiParent::create(['name' => 'A']);
        $parentB = RwiParent::create(['name' => 'B']);
        $child = RwiChild::create(['parent_id' => $parentA->id, 'amount' => 80, 'qty' => 2]);

        $this->assertEquals(80, (float) $parentA->total_amount);
        $this->assertEquals(0, (float) $parentB->total_amount);

        $child->parent()->associate($parentB)->save();
        $this->assertEquals(0, (float) $parentA->fresh()->total_amount);
        $this->assertEquals(80, (float) $parentB->fresh()->total_amount);

        $child->parent()->dissociate()->save();
        $this->assertEquals(0, (float) $parentB->fresh()->total_amount);
        $this->assertSame(0, $parentB->fresh()->child_count);
    }

    public function test_morph_to_associate_and_dissociate_invalidate_old_and_new_morph_parents(): void
    {
        $post = RwiPost::create(['title' => 'Post']);
        $video = RwiVideo::create(['title' => 'Video']);
        $note = RwiNote::create(['body' => 'hello', 'noteable_type' => RwiPost::class, 'noteable_id' => $post->id]);

        $this->assertSame(1, $post->note_count);
        $this->assertSame(0, $video->note_count);

        $note->noteable()->associate($video)->save();
        $this->assertSame(0, $post->fresh()->note_count);
        $this->assertSame(1, $video->fresh()->note_count);

        $note->noteable()->dissociate()->save();
        $this->assertSame(0, $video->fresh()->note_count);
    }

    public function test_custom_pivot_with_invalidates_flow_fields_handles_attach_update_detach_and_sync(): void
    {
        $parent = RwiParent::create(['name' => 'P']);
        $roleA = RwiRole::create(['name' => 'Admin']);
        $roleB = RwiRole::create(['name' => 'Editor']);

        $this->assertEquals(0, (float) $parent->role_weight_sum);

        $parent->roles()->attach($roleA->id, ['weight' => 5]);
        $this->assertEquals(5, (float) $parent->role_weight_sum);

        $parent->roles()->updateExistingPivot($roleA->id, ['weight' => 12]);
        $this->assertEquals(12, (float) $parent->role_weight_sum);

        FlowFieldBatch::defer(function () use ($parent, $roleB): void {
            $parent->roles()->sync([$roleB->id => ['weight' => 7]]);
        });
        $this->assertEquals(7, (float) $parent->role_weight_sum);

        $parent->roles()->detach($roleB->id);
        $this->assertEquals(0, (float) $parent->role_weight_sum);
    }

    public function test_custom_morph_pivot_with_invalidates_flow_fields_isolates_morph_parents(): void
    {
        $post = RwiPost::create(['title' => 'Post']);
        $video = RwiVideo::create(['title' => 'Video']);
        $tagA = RwiTag::create(['name' => 'PHP']);
        $tagB = RwiTag::create(['name' => 'Laravel']);

        $this->assertSame(0, $post->tag_count);
        $this->assertSame(0, $video->tag_count);
        $this->assertSame(0, $tagA->post_tag_count);

        $post->tags()->attach($tagA->id, ['score' => 3]);
        $this->assertSame(1, $post->tag_count);
        $this->assertSame(0, $video->tag_count);
        $this->assertSame(1, $tagA->post_tag_count);

        FlowFieldBatch::defer(function () use ($post, $tagB): void {
            $post->tags()->sync([$tagB->id => ['score' => 9]]);
        });
        $this->assertSame(1, $post->tag_count);
        $this->assertSame(0, $tagA->fresh()->post_tag_count);
        $this->assertSame(1, $tagB->fresh()->post_tag_count);

        $post->tags()->detach($tagB->id);
        $this->assertSame(0, $post->tag_count);
        $this->assertSame(0, $tagB->fresh()->post_tag_count);
    }
}

class RwiParent extends Model
{
    use HasFlowFields;

    protected $table = 'rwi_parents';

    protected $guarded = [];

    public function children(): HasMany
    {
        return $this->hasMany(RwiChild::class, 'parent_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(RwiRole::class, 'rwi_parent_role', 'parent_id', 'role_id')
            ->using(RwiParentRolePivot::class)
            ->withPivot('weight')
            ->withTimestamps();
    }

    public function roleLinks(): HasMany
    {
        return $this->hasMany(RwiParentRolePivot::class, 'parent_id');
    }

    #[FlowField(method: 'sum', relation: 'children', column: 'amount')]
    protected function totalAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'children', column: 'qty')]
    protected function totalQty(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'children')]
    protected function childCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'roleLinks', column: 'weight')]
    protected function roleWeightSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class RwiChild extends Model
{
    use InvalidatesFlowFields;

    protected $table = 'rwi_children';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        RwiParent::class => 'parent_id',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(RwiParent::class, 'parent_id');
    }
}

class RwiPost extends Model
{
    use HasFlowFields;

    protected $table = 'rwi_posts';

    protected $guarded = [];

    public function notes(): MorphMany
    {
        return $this->morphMany(RwiNote::class, 'noteable');
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(RwiTag::class, 'taggable', 'rwi_taggables', 'taggable_id', 'tag_id')
            ->using(RwiTaggablePivot::class)
            ->withPivot('score')
            ->withTimestamps();
    }

    #[FlowField(method: 'count', relation: 'notes')]
    protected function noteCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'tags')]
    protected function tagCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class RwiVideo extends Model
{
    use HasFlowFields;

    protected $table = 'rwi_videos';

    protected $guarded = [];

    public function notes(): MorphMany
    {
        return $this->morphMany(RwiNote::class, 'noteable');
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(RwiTag::class, 'taggable', 'rwi_taggables', 'taggable_id', 'tag_id')
            ->using(RwiTaggablePivot::class)
            ->withPivot('score')
            ->withTimestamps();
    }

    #[FlowField(method: 'count', relation: 'notes')]
    protected function noteCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'tags')]
    protected function tagCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class RwiNote extends Model
{
    use InvalidatesFlowFields;

    protected $table = 'rwi_notes';

    protected $guarded = [];

    protected array $morphFlowFieldTargets = ['noteable'];

    public function noteable(): MorphTo
    {
        return $this->morphTo();
    }
}

class RwiRole extends Model
{
    protected $table = 'rwi_roles';

    protected $guarded = [];
}

class RwiParentRolePivot extends Pivot
{
    use InvalidatesFlowFields;

    public $incrementing = true;

    protected $table = 'rwi_parent_role';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        RwiParent::class => 'parent_id',
    ];
}

class RwiTag extends Model
{
    use HasFlowFields;

    protected $table = 'rwi_tags';

    protected $guarded = [];

    public function posts(): MorphToMany
    {
        return $this->morphedByMany(RwiPost::class, 'taggable', 'rwi_taggables', 'tag_id', 'taggable_id');
    }

    #[FlowField(method: 'count', relation: 'posts')]
    protected function postTagCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class RwiTaggablePivot extends MorphPivot
{
    use InvalidatesFlowFields;

    protected $table = 'rwi_taggables';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        RwiTag::class => 'tag_id',
    ];

    protected array $morphFlowFieldTargets = ['taggable'];
}
