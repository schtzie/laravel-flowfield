<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Support\FlowFieldDefinition;
use Schtzie\FlowField\Tests\TestCase;

class OrderByStrategyOverrideTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('obs_owners', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('obs_projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('obs_owners');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('obs_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('obs_owners');
            $table->string('kind')->default('invoice');
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('obs_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('obs_projects');
            $table->integer('points')->default(0);
            $table->timestamps();
        });

        Schema::create('obs_tags', function (Blueprint $table): void {
            $table->id();
            $table->integer('weight')->default(0);
            $table->timestamps();
        });

        Schema::create('obs_owner_tag', function (Blueprint $table): void {
            $table->foreignId('owner_id')->constrained('obs_owners');
            $table->foreignId('tag_id')->constrained('obs_tags');
        });

        $alice = ObsOwner::create(['name' => 'Alice']);
        $bob = ObsOwner::create(['name' => 'Bob']);
        $carol = ObsOwner::create(['name' => 'Carol']);

        ObsEntry::create(['owner_id' => $alice->id, 'kind' => 'invoice', 'amount' => 100]);
        ObsEntry::create(['owner_id' => $bob->id, 'kind' => 'credit', 'amount' => 250]);

        $projectA = ObsProject::create(['owner_id' => $alice->id, 'title' => 'P1']);
        $projectB = ObsProject::create(['owner_id' => $bob->id, 'title' => 'P2']);
        ObsTask::create(['project_id' => $projectA->id, 'points' => 30]);
        ObsTask::create(['project_id' => $projectB->id, 'points' => 10]);

        $tagHigh = ObsTag::create(['weight' => 50]);
        $tagLow = ObsTag::create(['weight' => 5]);
        $alice->tags()->attach($tagLow->id);
        $bob->tags()->attach($tagHigh->id);
        // Carol has zero rows to verify 0/1/null ordering consistency.
        $this->assertNotNull($carol->id);
    }

    public function test_attribute_strategy_overrides_global_config(): void
    {
        config(['flowfield.order_by_strategy' => 'subquery']);

        $joinQuery = ObsOwner::orderByFlowField('join_sum', 'desc');
        $this->assertStringContainsString('left join', strtolower($joinQuery->toSql()));
        $this->assertSame(['Bob', 'Alice', 'Carol'], $joinQuery->pluck('name')->all());

        config(['flowfield.order_by_strategy' => 'join']);

        $subQuery = ObsOwner::orderByFlowField('subquery_sum', 'desc');
        $this->assertStringNotContainsString('left join', strtolower($subQuery->toSql()));
        $this->assertSame(['Bob', 'Alice', 'Carol'], $subQuery->pluck('name')->all());
    }

    public function test_scope_argument_takes_precedence_over_attribute_and_config(): void
    {
        config(['flowfield.order_by_strategy' => 'subquery']);

        $forcedJoin = ObsOwner::orderByFlowField('subquery_sum', 'desc', 'join');
        $this->assertStringContainsString('left join', strtolower($forcedJoin->toSql()));
        $this->assertSame(['Bob', 'Alice', 'Carol'], $forcedJoin->pluck('name')->all());

        config(['flowfield.order_by_strategy' => 'join']);

        $forcedSubquery = ObsOwner::orderByFlowField('join_sum', 'desc', 'subquery');
        $this->assertStringNotContainsString('left join', strtolower($forcedSubquery->toSql()));
        $this->assertSame(['Bob', 'Alice', 'Carol'], $forcedSubquery->pluck('name')->all());

        // Scope override to 'subquery' rescues a BelongsToMany field with attribute 'join'.
        $rescued = ObsOwner::orderByFlowField('btm_join_sum', 'desc', 'subquery');
        $this->assertSame(['Bob', 'Alice', 'Carol'], $rescued->pluck('name')->all());
    }

    public function test_global_join_config_still_falls_back_to_subquery_for_non_join_fields(): void
    {
        config(['flowfield.order_by_strategy' => 'join']);

        // 'invoice' (Alice) > 'credit' (Bob) > NULL (Carol) in descending order.
        $this->assertSame(['Alice', 'Bob', 'Carol'], ObsOwner::orderByFlowField('latest_kind', 'desc')->pluck('name')->all());
        $this->assertSame(['Bob', 'Alice', 'Carol'], ObsOwner::orderByFlowField('btm_sum', 'desc')->pluck('name')->all());
        $this->assertSame(['Alice', 'Bob', 'Carol'], ObsOwner::orderByFlowField('hmt_sum', 'desc')->pluck('name')->all());
    }

    public function test_global_null_config_defaults_to_subquery(): void
    {
        config(['flowfield.order_by_strategy' => null]);

        $query = ObsOwner::orderByFlowField('default_sum', 'desc');
        $this->assertStringNotContainsString('left join', strtolower($query->toSql()));
        $this->assertSame(['Bob', 'Alice', 'Carol'], $query->pluck('name')->all());
    }

    public function test_invalid_strategy_throws_in_definition_scope_and_config(): void
    {
        $caughtDefinition = false;
        try {
            new FlowFieldDefinition('bad', 'sum', 'entries', 'amount', [], null, null, false, null, 'joiin');
        } catch (InvalidArgumentException) {
            $caughtDefinition = true;
        }
        $this->assertTrue($caughtDefinition);

        $caughtEmpty = false;
        try {
            new FlowFieldDefinition('empty', 'sum', 'entries', 'amount', [], null, null, false, null, '');
        } catch (InvalidArgumentException) {
            $caughtEmpty = true;
        }
        $this->assertTrue($caughtEmpty);

        $caughtScope = false;
        try {
            ObsOwner::orderByFlowField('default_sum', 'desc', 'left_join');
        } catch (InvalidArgumentException) {
            $caughtScope = true;
        }
        $this->assertTrue($caughtScope);

        config(['flowfield.order_by_strategy' => 'bad_global']);
        $caughtConfig = false;
        try {
            ObsOwner::orderByFlowField('default_sum', 'desc');
        } catch (InvalidArgumentException) {
            $caughtConfig = true;
        }
        $this->assertTrue($caughtConfig);

        config(['flowfield.order_by_strategy' => 123]);
        $caughtNonString = false;
        try {
            ObsOwner::orderByFlowField('default_sum', 'desc');
        } catch (InvalidArgumentException) {
            $caughtNonString = true;
        }
        $this->assertTrue($caughtNonString);
    }

    public function test_explicit_join_throws_for_lookup_of_many_belongs_to_many_and_through(): void
    {
        $caughtLookupDef = false;
        try {
            new FlowFieldDefinition('l', 'lookup', 'entries', 'kind', [], null, null, false, null, 'join');
        } catch (InvalidArgumentException) {
            $caughtLookupDef = true;
        }
        $this->assertTrue($caughtLookupDef);

        $caughtOfManyDef = false;
        try {
            new FlowFieldDefinition('m', 'lookup', 'entries', 'kind', [], null, null, false, 'latest', 'join');
        } catch (InvalidArgumentException) {
            $caughtOfManyDef = true;
        }
        $this->assertTrue($caughtOfManyDef);

        foreach (['btm_join_sum', 'btm_sum', 'hmt_join_sum', 'hmt_sum'] as $field) {
            $explicitScope = in_array($field, ['btm_sum', 'hmt_sum'], true) ? 'join' : null;
            $joinQuery = ObsOwner::orderByFlowField($field, 'desc', $explicitScope);
            $this->assertStringContainsString('left join', strtolower($joinQuery->toSql()));

            $subQuery = ObsOwner::orderByFlowField($field, 'desc', 'subquery');
            $this->assertSame($subQuery->pluck('name')->all(), $joinQuery->pluck('name')->all());
        }

        $caughtLatest = false;
        try {
            ObsOwner::orderByFlowField('latest_kind', 'desc', 'join');
        } catch (InvalidArgumentException) {
            $caughtLatest = true;
        }
        $this->assertTrue($caughtLatest, "Expected InvalidArgumentException for field 'latest_kind' with explicit join strategy.");
    }
}

class ObsOwner extends Model
{
    use HasFlowFields;

    protected $table = 'obs_owners';

    protected $guarded = [];

    public function entries(): HasMany
    {
        return $this->hasMany(ObsEntry::class, 'owner_id');
    }

    public function projects(): HasMany
    {
        return $this->hasMany(ObsProject::class, 'owner_id');
    }

    public function tasks(): HasManyThrough
    {
        return $this->hasManyThrough(ObsTask::class, ObsProject::class, 'owner_id', 'project_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ObsTag::class, 'obs_owner_tag', 'owner_id', 'tag_id');
    }

    #[FlowField(method: 'sum', relation: 'entries', column: 'amount')]
    protected function defaultSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'entries', column: 'amount', orderByStrategy: 'join')]
    protected function joinSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'entries', column: 'amount', orderByStrategy: 'subquery')]
    protected function subquerySum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'entries', column: 'kind', ofMany: 'latest')]
    protected function latestKind(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'tags', column: 'weight')]
    protected function btmSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'tags', column: 'weight', orderByStrategy: 'join')]
    protected function btmJoinSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'tasks', column: 'points')]
    protected function hmtSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'tasks', column: 'points', orderByStrategy: 'join')]
    protected function hmtJoinSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class ObsProject extends Model
{
    protected $table = 'obs_projects';

    protected $guarded = [];
}

class ObsEntry extends Model
{
    protected $table = 'obs_entries';

    protected $guarded = [];
}

class ObsTask extends Model
{
    protected $table = 'obs_tasks';

    protected $guarded = [];
}

class ObsTag extends Model
{
    protected $table = 'obs_tags';

    protected $guarded = [];
}
