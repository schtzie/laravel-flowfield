<?php

namespace Schtzie\FlowField\Benchmarks\Support;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;

class BenchOrg extends Model
{
    use HasFlowFields;

    protected $table = 'bench_orgs';

    protected $guarded = [];

    public function customers()
    {
        return $this->hasMany(BenchCustomer::class, 'org_id');
    }

    public function orders()
    {
        return $this->hasManyThrough(BenchOrder::class, BenchCustomer::class, 'org_id', 'customer_id');
    }

    #[FlowField(method: 'count', relation: 'customers')]
    protected function customerCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'orders')]
    protected function orderCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'customers', column: 'name', ofMany: 'latest')]
    protected function latestCustomerName(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchCustomer extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    protected $table = 'bench_customers';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        BenchOrg::class => 'org_id',
    ];

    public function org()
    {
        return $this->belongsTo(BenchOrg::class, 'org_id');
    }

    public function orders()
    {
        return $this->hasMany(BenchOrder::class, 'customer_id');
    }

    public function lines()
    {
        return $this->hasManyThrough(BenchLine::class, BenchOrder::class, 'customer_id', 'order_id');
    }

    public function tags()
    {
        return $this->belongsToMany(BenchTag::class, 'bench_customer_tag', 'customer_id', 'tag_id');
    }

    public function projects()
    {
        return $this->hasMany(BenchProject::class, 'customer_id');
    }

    public function tasks()
    {
        return $this->hasManyThrough(BenchTask::class, BenchProject::class, 'customer_id', 'project_id');
    }

    public function primaryTask()
    {
        return $this->hasOneThrough(BenchTask::class, BenchProject::class, 'customer_id', 'project_id');
    }

    public function referrals()
    {
        return $this->hasMany(self::class, 'referred_by_id');
    }

    public function directLines()
    {
        return $this->hasMany(BenchLine::class, 'customer_id');
    }

    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount')]
    protected function balance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount', cacheKey: 'bal')]
    protected function customKeyBalance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount', ttl: 0)]
    protected function liveBalance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount', ttl: 300)]
    protected function shortTtlBalance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines')]
    protected function entryCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'avg', relation: 'directLines', column: 'amount')]
    protected function avgEntry(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'average', relation: 'directLines', column: 'amount')]
    protected function avgAliasEntry(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount', distinct: true)]
    protected function distinctAmountSum(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'avg', relation: 'directLines', column: 'amount', distinct: true)]
    protected function distinctAmountAvg(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'min', relation: 'directLines', column: 'amount')]
    protected function minEntry(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'max', relation: 'directLines', column: 'amount')]
    protected function maxEntry(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'exists', relation: 'directLines')]
    protected function hasEntries(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'doesnt_exist', relation: 'directLines')]
    protected function hasNoEntries(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['type' => ['not_in', ['credit']]])]
    protected function notInTypeCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['amount' => ['not_between', 100, 999]])]
    protected function notBetweenAmountCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['created_at' => ['date', '>=', '2020-01-01']])]
    protected function dateCreatedCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', column: 'type', distinct: true)]
    protected function distinctTypeCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount', where: ['amount' => ['>', 0]])]
    protected function positiveBalance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['amount' => ['>=', 1000]])]
    protected function largeEntryCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['amount' => ['<', 100]])]
    protected function smallEntryCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['amount' => ['<=', 50]])]
    protected function uptoEntryCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['amount' => ['!=', 0]])]
    protected function nonZeroCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['type' => ['<>', 'credit']])]
    protected function nonCreditCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['reference' => ['like', 'INV-%']])]
    protected function invoiceLikeCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['amount' => ['between', 100, 999]])]
    protected function midRangeCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['voided_at' => null])]
    protected function activeEntryCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount', where: ['voided_at' => ['not_null']])]
    protected function voidedTotal(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'directLines', where: ['type' => ['invoice', 'fee']])]
    protected function invoiceOrFeeCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'directLines', column: 'type', ofMany: 'latest')]
    protected function latestEntryType(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'directLines', column: 'type', ofMany: 'oldest')]
    protected function oldestEntryType(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'directLines', column: 'amount', ofMany: 'max')]
    protected function maxEntryAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'directLines', column: 'amount', ofMany: 'min')]
    protected function minEntryAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'directLines', column: 'type', ofMany: ['amount', 'max'])]
    protected function typeOfLargestEntry(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'directLines', column: 'amount', where: ['type' => 'invoice'], ofMany: 'latest')]
    protected function latestInvoiceAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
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

    #[FlowField(method: 'sum', relation: 'tasks', column: 'points')]
    protected function taskPoints(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'primaryTask', column: 'points')]
    protected function primaryTaskPoints(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'referrals')]
    protected function referralCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchOrderStrategyCustomer extends BenchCustomer
{
    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount', orderByStrategy: 'join')]
    protected function balanceJoinAttr(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'directLines', column: 'amount', orderByStrategy: 'subquery')]
    protected function balanceSubqueryAttr(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchOrder extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    protected $table = 'bench_orders';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        BenchCustomer::class => 'customer_id',
    ];

    public function lines()
    {
        return $this->hasMany(BenchLine::class, 'order_id');
    }

    #[FlowField(method: 'sum', relation: 'lines', column: 'amount')]
    protected function totalAmount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'lines')]
    protected function lineCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'exists', relation: 'lines')]
    protected function hasLines(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchLine extends Model
{
    use InvalidatesFlowFields;
    use SoftDeletes;

    protected $table = 'bench_lines';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        BenchOrder::class => 'order_id',
        BenchCustomer::class => 'customer_id',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(BenchCustomer::class, 'customer_id');
    }
}

class BenchItem extends Model
{
    use HasFlowFields;

    protected $table = 'bench_items';

    protected $guarded = [];

    public function movements()
    {
        return $this->hasMany(BenchStockMovement::class, 'item_id');
    }

    #[FlowField(method: 'sum', relation: 'movements', column: 'quantity')]
    protected function inventoryQty(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'movements', column: 'quantity', where: ['movement_type' => 'purchase'])]
    protected function totalReceived(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'movements', column: 'movement_type', distinct: true)]
    protected function distinctMovementTypes(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchStockMovement extends Model
{
    use InvalidatesFlowFields;
    use SoftDeletes;

    protected $table = 'bench_stock_movements';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        BenchItem::class => 'item_id',
    ];
}

class BenchPost extends Model
{
    use HasFlowFields;

    protected $table = 'bench_posts';

    protected $guarded = [];

    public function comments()
    {
        return $this->morphMany(BenchComment::class, 'commentable');
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'comments', column: 'length')]
    protected function totalCommentLength(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'avg', relation: 'comments', column: 'length')]
    protected function avgCommentLength(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'comments', column: 'body', ofMany: 'latest')]
    protected function latestCommentBody(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'comments', column: 'body', ofMany: 'oldest')]
    protected function oldestCommentBody(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'comments', column: 'body', ofMany: ['length', 'max'])]
    protected function longestCommentBody(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'comments', column: 'body', where: ['length' => ['<', 30]], ofMany: 'latest')]
    protected function shortLatestComment(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchVideo extends Model
{
    use HasFlowFields;

    protected $table = 'bench_videos';

    protected $guarded = [];

    public function comments()
    {
        return $this->morphMany(BenchComment::class, 'commentable');
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'lookup', relation: 'comments', column: 'body', ofMany: 'latest')]
    protected function latestCommentBody(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchComment extends Model
{
    use InvalidatesFlowFields;

    protected $table = 'bench_comments';

    protected $guarded = [];

    protected array $morphFlowFieldTargets = ['commentable'];
}

class BenchTag extends Model
{
    protected $table = 'bench_tags';

    public $timestamps = false;

    protected $guarded = [];
}

class BenchPivotTag extends BenchTag
{
    use HasFlowFields;

    public function posts(): MorphToMany
    {
        return $this->morphedByMany(BenchMorphPivotPost::class, 'taggable', 'bench_taggables', 'tag_id', 'taggable_id');
    }

    #[FlowField(method: 'count', relation: 'posts')]
    protected function pivotPostCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchMorphPivotPost extends BenchPost
{
    public function tags(): MorphToMany
    {
        return $this->morphToMany(BenchPivotTag::class, 'taggable', 'bench_taggables', 'taggable_id', 'tag_id')
            ->using(BenchTaggablePivot::class)
            ->withPivot('score')
            ->withTimestamps();
    }

    #[FlowField(method: 'count', relation: 'tags')]
    protected function pivotTagCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

class BenchTaggablePivot extends MorphPivot
{
    use InvalidatesFlowFields;

    protected $table = 'bench_taggables';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        BenchPivotTag::class => 'tag_id',
    ];

    protected array $morphFlowFieldTargets = ['taggable'];
}

class BenchProject extends Model
{
    protected $table = 'bench_projects';

    protected $guarded = [];
}

class BenchTask extends Model
{
    protected $table = 'bench_tasks';

    protected $guarded = [];
}

class BenchCycleNode extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    protected $table = 'bench_cycle_nodes';

    protected $guarded = [];

    protected array $flowFieldTargets = [
        self::class => 'parent_id',
    ];

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    #[FlowField(method: 'count', relation: 'children')]
    protected function childCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}
