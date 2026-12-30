← Back to [README](../README.md) · [Docs Index](README.md)

# Relationships and Invalidation

Polymorphic relations, the 11-relationship support matrix, multi-hop invalidation, `FlowFieldBatch` deferral, and pivot invalidation patterns.

## Polymorphic Relations (`morphMany` / `morphOne`)

Define FlowFields on polymorphic parent models using `morphMany` or `morphOne`:

```php
class Post extends Model
{
    use HasFlowFields;

    public function comments()
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'comments', column: 'length')]
    protected function totalCommentLength(): Attribute { ... }

    #[FlowField(method: 'exists', relation: 'comments')]
    protected function hasComments(): Attribute { ... }

    #[FlowField(method: 'avg', relation: 'comments', column: 'length')]
    protected function averageCommentLength(): Attribute { ... }
}

class Video extends Model
{
    use HasFlowFields;

    public function comments()
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute { ... }
}
```

Laravel's morph-type constraint scopes each parent type so `Post` and `Video` aggregates stay isolated.

### Polymorphic Child Invalidation (`morphFlowFieldTargets`)

Declare `$morphFlowFieldTargets` on the child model. Declaring an empty `$flowFieldTargets = []` is optional on morph-only models:

```php
class Comment extends Model
{
    use InvalidatesFlowFields;

    protected array $morphFlowFieldTargets = ['commentable'];
}
```

Each string entry resolves `{name}_type` and `{name}_id` automatically. Custom `Relation::morphMap()` aliases are resolved via `FlowFieldCalculator::resolveMorphTargetClass()`, which honors `Relation::enforceMorphMap()` (`Relation::requiresMorphMap()`), rejects unmapped raw class names when a morph map is enforced, and validates that resolved targets are concrete Eloquent `Model` subclasses using either `HasFlowFields` or `InvalidatesFlowFields` (so pure-relay polymorphic models without `HasFlowFields` also propagate multi-hop invalidations).

| Event | Behavior |
|---|---|
| `created` | Invalidates the current morph parent after commit |
| `deleted` | Invalidates the current morph parent after commit |
| `restored` | Invalidates the current morph parent after commit (when the model supports SoftDeletes) |
| `updated` (relevant column) | Invalidates the current morph parent after commit |
| `updated` (irrelevant column) | Skipped by column-diff check |
| `updated` (morph target changed) | Invalidates both old and new parent after commit |

```php
$comment->update([
    'commentable_type' => Video::class,
    'commentable_id'   => $video->id,
]);
// Post's FlowFields invalidated (old parent)
// Video's FlowFields invalidated (new parent)
```

For non-standard column names, pass an explicit pair:

```php
protected array $morphFlowFieldTargets = [
    ['type' => 'subject_type', 'id' => 'subject_id'],
];
```

Multiple morph targets can be declared together:

```php
protected array $morphFlowFieldTargets = [
    'commentable',
    'taggable',
];
```

When your application registers custom morph aliases in `AppServiceProvider::boot()`, `InvalidatesFlowFields` resolves them through `Relation::getMorphedModel()` automatically:

```php
use App\Models\Post;
use App\Models\Video;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Map short morph aliases stored in commentable_type to model classes.
 */
Relation::enforceMorphMap([
    'post' => Post::class,
    'video' => Video::class,
]);
```

## Relationship Support Matrix

| Relationship | `calculate` / `calculateMany` | `calculateBatch` (`withFlowFields` / `flowfield:warm`) | `ofMany` | `orderByFlowField` (`subquery` vs `join`) | `InvalidatesFlowFields` |
|---|---|---|---|---|---|
| `HasOne` | Yes (coalesced) | Grouped `GROUP BY`; `ofMany` via `ROW_NUMBER()` | Yes | `subquery` and `join` | `$flowFieldTargets` on child |
| `HasMany` | Yes (coalesced) | Grouped `GROUP BY`; `ofMany` via `ROW_NUMBER()` | Yes | `subquery` and `join` | `$flowFieldTargets` on child |
| `MorphOne` | Yes (coalesced) | Grouped `GROUP BY` (morph-scoped); `ofMany` via `ROW_NUMBER()` | Yes | `subquery` and `join` | `$morphFlowFieldTargets` on child |
| `MorphMany` | Yes (coalesced) | Grouped `GROUP BY` (morph-scoped); `ofMany` via `ROW_NUMBER()` | Yes | `subquery` and `join` | `$morphFlowFieldTargets` on child |
| `BelongsTo` | Yes (coalesced) | Grouped `GROUP BY` (owner key); plain `lookup` via `IN (...)` | No (throws) | No (throws) | Automatic self-invalidation on child FK updates (`associate`/`dissociate`/FK update + `save`); manual when parent record itself changes |
| `BelongsToMany` | Yes (coalesced) | Grouped `GROUP BY` (no `pivot_*` columns) | No (throws) | `subquery` and `join` | Manual for standard pivots; automatic with `->using(CustomPivot::class)` + `InvalidatesFlowFields` |
| `HasManyThrough` | Yes (coalesced) | Grouped `GROUP BY` | No (throws) | `subquery` and `join` | Multi-hop when both child and intermediate models use `InvalidatesFlowFields` (up to `max_invalidation_depth`) |
| `HasOneThrough` | Yes (coalesced) | Grouped `GROUP BY` | No (throws) | `subquery` and `join` | Multi-hop when both child and intermediate models use `InvalidatesFlowFields` (up to `max_invalidation_depth`) |
| `MorphTo` | Yes (coalesced) | Grouped `GROUP BY` per resolved morph type | No (throws) | No (throws) | Automatic self-invalidation on child FK/morph-type updates (`associate`/`dissociate`/column update + `save`); manual when target record itself changes |
| `MorphToMany` | Yes (coalesced) | Grouped `GROUP BY` (morph-scoped, no `pivot_*` columns) | No (throws) | `subquery` and `join` | Manual for standard pivots; automatic with `->using(CustomMorphPivot::class)` + `InvalidatesFlowFields` |
| `MorphedByMany` | Yes (coalesced) | Grouped `GROUP BY` (morph-scoped, no `pivot_*` columns) | No (throws) | `subquery` and `join` | Manual for standard pivots; automatic with `->using(CustomMorphPivot::class)` + `InvalidatesFlowFields` |

Notes on the matrix:

- `ofMany` requires `method: 'lookup'` and throws `InvalidArgumentException` for any relation other than `HasOneOrMany` or `MorphOneOrMany`.
- Unresolved `MorphTo` records (where morph type is `null` or `''`, foreign key is `null`, the target is not a concrete `Model` subclass, or a raw class name is unmapped under `Relation::enforceMorphMap()`) are detected by probing on an empty model instance and short-circuit directly to empty values (`0` for `sum`/`count`, `false` for `exists`, `true` for `doesnt_exist`, `null` for `avg`/`average`/`min`/`max`/`lookup`) without issuing SQL or fataling in Eloquent's `morphInstanceTo()`.
- Inside `calculateBatch()`:
  - `HasOneOrMany` / `MorphOneOrMany` `ofMany` lookups batch via `ROW_NUMBER() OVER (PARTITION BY fk ORDER BY ...)` with portable `NULLS LAST` ordering (and `WHERE order_col IS NOT NULL` for non-`'latest'`/`'oldest'` selectors) on PostgreSQL, MySQL `>= 8.0.0`, MariaDB `>= 10.2.0`, SQLite `>= 3.25.0`, and SQL Server `>= 9.0`, falling back automatically to per-model `calculateMany()` on older versions, unsupported drivers, `column: '*'`, or relations with `limit`, `offset`, `groups`, `havings`, `unions`, or `distinct`.
  - `BelongsTo` (non-`MorphTo`) plain `lookup` fields with `column !== '*'` batch via chunked `WHERE owner_key IN (...)` queries.
  - Other plain `lookup` fields still fall back to per-model `calculateMany()`. Use `withFlowFieldsIfMissing()` (or `FlowFieldCache::warmBatch(..., onlyMissing: true)`) on warm lists so cached entries skip SQL recalculation.
- All batched `whereIn()` queries chunk at `500` deduplicated keys per query, call `->reorder()` before aggregating (so relation default `orderBy` clauses never break strict SQL `GROUP BY`), and qualify aggregate columns against the related table.
- `orderByFlowField()` supports `'join'` for aggregate methods (`sum`, `count`, `avg`, `average`, `min`, `max`, `exists`, `doesnt_exist`) without `ofMany` across `HasOneOrMany`, `MorphOneOrMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough`. When `'join'` comes from global config, `lookup` and `ofMany` fall back to `'subquery'`; explicit `'join'` on `lookup` or `ofMany` throws `InvalidArgumentException`. `BelongsTo` and `MorphTo` always throw `InvalidArgumentException`.
- `MorphedByMany` extends `MorphToMany`, so `calculateBatch()` applies its pivot morph-type constraint automatically even under `Relation::noConstraints()`.
- `calculateMany()` and `calculateBatch()` use `->toBase()->select([])->selectRaw(...)` so `BelongsToMany`, `MorphToMany`, and `MorphedByMany` queries do not leak `pivot_*` columns under strict SQL `GROUP BY`.
- Global scopes (`SoftDeletes` and custom `addGlobalScope()` definitions) and explicit removals (`withTrashed()`, `onlyTrashed()`, `withoutGlobalScope()`) are preserved across `calculate()`, `calculateMany()`, `calculateBatch()`, `ofMany`, and `orderByFlowField()`.
- Bare `morphOne` and `hasOneThrough` relations without `ofMany()`, `latestOfMany()`, or a narrowing `where()` follow Eloquent SQL semantics (no implicit `LIMIT 1` in aggregate `GROUP BY` queries).
- Laravel 11.21+ `->chaperone()` relations are compatible without changes: `chaperone()` only attaches an `afterQuery()` hydration hook and does not modify SQL, `wheres`, or `removedScopes()`. `InvalidatesFlowFields` still requires `$flowFieldTargets` or `$morphFlowFieldTargets` on the child model.

### Why Dot-Notation Relationships Are Not Supported

`#[FlowField(relation: 'orders.lines')]` is intentionally not supported. Every calculation, batching, sorting, and column-diff path expects `relation` to resolve to a single Eloquent `Relation` method (`$parent->{$definition->relation}()`):

- **Join complexity and fan-out risk**: multi-hop `JOIN` chains across mixed cardinalities (`HasMany -> BelongsTo`, `BelongsToMany -> HasMany`) can multiply rows and inflate `SUM` / `COUNT` totals unless constrained carefully.
- **Intermediate scopes and polymorphism**: every hop would need to preserve global scopes (`SoftDeletes` included), `removedScopes()`, custom relation `where()` clauses, `morphType` filters, and unique aliases for self-referencing chains. `MorphTo` hops cannot be joined to a single SQL table.
- **Column ambiguity and invalidation tracking**: unqualified `column` and `where` keys must be qualified against the leaf alias, and `InvalidatesFlowFields::getAffectedFields()` compares changes from the direct source model rather than intermediate tables.

Use these alternatives instead:

- **2 hops (one intermediate model)**: define a standard `hasManyThrough()` or `hasOneThrough()` relationship, which works across `calculate()`, `calculateMany()`, `calculateBatch()`, `orderByFlowField()`, and `SoftDeletes`.
- **3+ hops**: maintain FlowFields at the intermediate level with multi-hop `InvalidatesFlowFields` (default `max_invalidation_depth: 5`), or return a single `Relation` object from a deep-relationship package.

### Through Relations and `SoftDeletes` Scopes

Use `hasManyThrough()` or `hasOneThrough()` for 2-hop aggregates, and chain `withTrashed()` or `onlyTrashed()` when soft-deleted records should be included. `FlowFieldCalculator` and `orderByFlowField()` preserve `removedScopes()` and base relation constraints:

```php
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;

class Organization extends Model
{
    use HasFlowFields;

    /**
     * All active order lines belonging to this organization through orders.
     */
    public function orderLines(): HasManyThrough
    {
        return $this->hasManyThrough(OrderLine::class, Order::class);
    }

    /**
     * Include soft-deleted order lines (related model) in historical revenue totals.
     * Chain ->withTrashedParents() as well if intermediate Order rows may also be soft-deleted.
     */
    public function orderLinesWithTrashed(): HasManyThrough
    {
        return $this->hasManyThrough(OrderLine::class, Order::class)
            ->withTrashed();
    }

    #[FlowField(method: 'sum', relation: 'orderLines', column: 'amount')]
    protected function activeLineTotal(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'sum', relation: 'orderLinesWithTrashed', column: 'amount')]
    protected function historicalLineTotal(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}
```

`orderByFlowField()` on `HasManyThrough` and `HasOneThrough` relations supports both `'subquery'` and opt-in `'join'` strategies for aggregate methods (explicit `'join'` on `lookup` or `ofMany` throws `InvalidArgumentException`).

## Automatic Invalidation (`InvalidatesFlowFields`)

`InvalidatesFlowFields` hooks Eloquent `created`, `updated`, `deleted`, and (when present) `restored` events, deferring cache invalidation and optional `auto_warm` via `DB::afterCommit()`. If a database transaction rolls back, cached values are neither wiped nor overwritten with uncommitted data.

When a parent model also uses `InvalidatesFlowFields`, invalidations propagate recursively up the parent chain (for example, `OrderLine -> Order -> Customer`) up to `flowfield.max_invalidation_depth` (default `5`) with cycle protection. Both the child and every intermediate model must use `InvalidatesFlowFields`. Even if a non-pointer update leaves `$affectedFields` empty on an intermediate `HasFlowFields` parent (for example, `Order` declares only an unfiltered `count('*')`), propagation still continues to `Customer` without invalidating or auto-warming `Order`. Cross-connection parent targets resolve their own connection (`(new $targetClass)->getConnectionName() ?? $this->getConnectionName()`) for cache keys, ancestor pointer queries, and `auto_warm` while keeping `afterCommit()` attached to the child's write connection; `BackedEnum` foreign/morph IDs are normalized to their backing `int|string` value. `loadParentForPropagation()` removes `SoftDeletingScope` for pointer-only traversal (never used during `auto_warm` parent loading), so propagation continues through soft-deleted intermediate parents without re-warming deleted records. Trait detection delegates to `FlowFieldCache::usesInvalidatesFlowFields()`, which is cleared by `FlowFieldCache::resetMemoizedState()` and kept warm by `flushL1()`.

```php
use Illuminate\Database\Eloquent\Model;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;

/**
 * Leaf source model: notifies its parent Order after commit.
 */
class OrderLine extends Model
{
    use InvalidatesFlowFields;

    // Map: ParentModel::class => 'foreign_key_on_this_table'
    protected array $flowFieldTargets = [
        Order::class => 'order_id',
    ];
}

/**
 * Intermediate model: holds Order FlowFields and propagates further up to Customer.
 * Non-pointer updates still propagate to Customer even when Order's own $affectedFields is empty,
 * without invalidating or auto-warming Order itself. Pure relay models can also omit HasFlowFields.
 */
class Order extends Model
{
    use HasFlowFields;
    use InvalidatesFlowFields;

    protected array $flowFieldTargets = [
        Customer::class => 'customer_id',
    ];
}
```

### Aggregating 3+ Hop Relationships

For chains with three or more hops (for example, `Organization -> Customer -> Order -> OrderLine`), keep the FlowField at the 2-hop level (`Customer`) using `hasManyThrough()`, relay invalidations through every intermediate model, and sum the cached child FlowFields at the root in PHP:

```php
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;

/**
 * Leaf source model: notifies Order after commit.
 */
class OrderLine extends Model
{
    use InvalidatesFlowFields;

    protected array $flowFieldTargets = [
        Order::class => 'order_id',
    ];
}

/**
 * Pure relay model: omit HasFlowFields when Order defines no FlowFields of its
 * own so column-diff checks never block propagation to Customer.
 */
class Order extends Model
{
    use InvalidatesFlowFields;

    protected array $flowFieldTargets = [
        Customer::class => 'customer_id',
    ];
}

/**
 * 2-hop aggregate holder: caches total_revenue across orders and lines.
 */
class Customer extends Model
{
    use HasFlowFields;

    public function orderLines(): HasManyThrough
    {
        return $this->hasManyThrough(OrderLine::class, Order::class);
    }

    #[FlowField(method: 'sum', relation: 'orderLines', column: 'amount')]
    protected function totalRevenue(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

/**
 * Root model (plain Eloquent): aggregate cached Customer FlowFields in PHP.
 */
class Organization extends Model
{
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function calculateTotalRevenue(): float
    {
        return (float) $this->customers()
            ->withFlowFields('total_revenue')
            ->get()
            ->sum(fn (Customer $customer): float => (float) $customer->total_revenue);
    }
}
```

#### Calling Rules for 3+ Hop Aggregation

Choose the calling pattern based on whether you read one root model or a collection:

- **Single `Organization`:** call `$organization->calculateTotalRevenue()` directly (`2` queries on Laravel 11+ because `withFlowFields()` always runs `warmBatch()`; `1` query only when reading already-warm `customers` without `withFlowFields()`; `1 + N` on Laravel 10 even when L2 is warm because the `retrieved` fallback calls `calcFlowFields()` per `Customer`).
- **Multiple `Organization` models (list / loop):** do not call `$org->calculateTotalRevenue()` inside a loop. Eager-load `customers` with `withFlowFields('total_revenue')` so `Builder::afterQuery()` attaches to the eager-load query (`customers WHERE organization_id IN (...)`) and runs one grouped `warmBatch()` query on Laravel 11+ (`3` queries cold or re-warming; `2` queries when omitting `withFlowFields()` against already-warm caches):

```php
// Single Organization (Laravel 11+): 2 queries (withFlowFields() always runs warmBatch())
$orgRevenue = $organization->calculateTotalRevenue();

// Multiple Organizations (Laravel 11+): 3 queries (organizations, customers, 1 GROUP BY)
$orgs = Organization::with([
    'customers' => fn ($query) => $query->withFlowFields('total_revenue'),
])->get();

foreach ($orgs as $org) {
    $revenue = (float) $org->customers
        ->sum(fn (Customer $customer): float => (float) $customer->total_revenue);
}
```

| Calling Scenario | N+1? | Query Count |
|---|---|---|
| Single `Organization` with `withFlowFields()` (Laravel 11+) | No | `2` (`customers` + `1` `GROUP BY` from `warmBatch()`, even if already cached) |
| Single `Organization` reading warm cache without `withFlowFields()` | No | `1` (`customers`; reads `total_revenue` from L1/L2) |
| Single `Organization` with `withFlowFields()` (Laravel 10) | Yes | `1 + N` (`retrieved` fallback calls `calcFlowFields()` per `Customer`, even if L2 is warm) |
| Loop calling `$org->calculateTotalRevenue()` | Yes | `N` `customers()` queries (plus up to `N` `warmBatch()` queries on Laravel 11+) |
| Eager-loaded `Organization::with(['customers' => ...])` (Laravel 11+) | No | `3` (`organizations`, `customers WHERE organization_id IN (...)`, and `1` `GROUP BY`) |
| Eager-loaded `Organization::with('customers')->get()` (warm cache) | No | `2` (no aggregate query) |
| Resolved `ttl: 0` (attribute or global `cache.ttl => 0`) | Yes | `1 + N` single / `2 + N` eager-loaded (always bypasses L1 and L2 caches) |

- **Large customer counts (`l1_max_entries`):** the default `flowfield.l1_max_entries` is `500` with FIFO eviction. When a single `Organization` or eager-load fetches more than `500` `Customer` models, oldest L1 entries are evicted during `warmBatch()`, so `->sum(...)` triggers extra L2 Redis round-trips (still `0` extra SQL when L2 is warm). For hundreds or thousands of `Customer` rows per `Organization`, or when `orderByFlowField()` is needed on `Organization`, store `organization_id` directly on `orders` to collapse the path back to 2-hop `hasManyThrough()`.
- **Do not aggregate a virtual FlowField as a SQL column:** `#[FlowField(method: 'sum', relation: 'customers', column: 'total_revenue')]` fails with a column-not-found SQL error because `total_revenue` is cached virtually, not stored on the `customers` table.
- **When `orderByFlowField()` is needed at `Organization`:** store `organization_id` directly on `orders` (`Organization -> Order -> OrderLine` via `hasManyThrough()`), and add `Organization::class => 'organization_id'` to `Order::$flowFieldTargets`. Alternatively, return a single Eloquent `Relation` object from a deep-relationship package and verify batch/sort compatibility separately.

### Supported Inserting and Updating Mechanisms

`InvalidatesFlowFields` handles every relationship write method that fires Eloquent model events (`created`, `updated`, `deleted`, or `restored`) with changed attributes:

| Relationship / Scope | Automatically Supported Methods | Why It Works |
|---|---|---|
| `HasOne`, `HasMany`, `MorphOne`, `MorphMany` | `save()`, `saveMany()`, `create()`, `forceCreate()`, `createMany()`, `forceCreateMany()` | Each method calls `$model->save()` per record, firing `created` or `updated`. Wrap `*Many()` calls in `FlowFieldBatch::defer()` for bulk writes. |
| `HasOne`, `HasMany`, `MorphOne`, `MorphMany` | `firstOrCreate()`, `createOrFirst()`, `updateOrCreate()`, `restoreOrCreate()`, `createOrRestore()`, `incrementOrCreate()` (Laravel 11.41+), `push()` | Persist through `$model->save()`, `restore()`, or `increment()` (`push()` recurses into loaded dirty relations). |
| Model instance updates | `update()`, `increment()`, `decrement()`, `incrementEach()` / `decrementEach()` (Laravel 13.x with `Model::incrementEach()`), `touch()` / `$touches` | On persisted models (`$model->exists === true`), Laravel calls `syncChanges()` before firing `updated`, so `getAffectedFields()` sees changed columns. Earlier Laravel versions without `Model::incrementEach()` forward directly to the query builder without firing events or scoping to the model key. `touch()` triggers `updated`, which column-diff skips if `updated_at` is unused. |
| `BelongsTo`, `MorphTo` | `associate()` + `$child->save()`, `dissociate()` + `$child->save()`, direct FK/morph column updates + `save()`/`update()` | `associate()`, `dissociate()`, and direct FK/morph column updates trigger `updated` with `wasChanged()`, invalidating declared parent targets (both old and new parent, or old parent on `dissociate()`). `HasFlowFields::bootHasFlowFields()` also listens on `updated` to self-invalidate affected local `BelongsTo` / `MorphTo` FlowFields on the child model itself after commit (or inside `FlowFieldBatch::defer()`). Updating the parent/target record itself does not reverse-invalidate child FlowFields: call `$child->flushFlowFields()` or set `ttl: 0` when parent edits must reflect immediately on child models. |
| `BelongsToMany`, `MorphToMany`, `MorphedByMany` (with `->using(...)`) | `attach()`, `attachOrFail()`, `detach()`, `detachOrFail()`, `updateExistingPivot()`, `sync()`, `toggle()` | When a custom `Pivot` or `MorphPivot` class uses `InvalidatesFlowFields`, Laravel calls `$pivot->save()` / `$pivot->delete()` per row (firing `created`, `updated` when dirty, and `deleted`). Wrap bulk `sync()` / `toggle()` calls in `FlowFieldBatch::defer()`. |

Non-event paths (`upsert()`, `*Quietly()`, query-builder `where()->increment()` / `decrement()` / `update()` / `delete()`, `Model::insert()`, raw SQL, and standard pivots without `->using(...)`) bypass model events and still require [Batch Deferral and Mass Query Invalidations](#batch-deferral-and-mass-query-invalidations-flowfieldbatch) or [Pivot Invalidation](#pivot-invalidation).

Verified against `laravel/framework v13.49.0` source code (`HasOneOrMany`, `BelongsTo`, `BelongsToMany`, `InteractsWithPivotTable`, and `Model`). On Laravel `10.0.0`, where `MorphToMany::newPivot()` omits the morph type column from `detach()` attributes, `InvalidatesFlowFields` falls back to `MorphPivot::$morphClass`.

#### Reassigning Parents and Updating Counters

`associate()`, `dissociate()`, and persisted-model counter helpers fire `updated` events automatically when saved, while query-builder increments bypass events and need explicit recording:

```php
use Schtzie\FlowField\Support\FlowFieldBatch;

// BelongsTo: move a child entry from parent A to parent B, then detach it.
// Both old and new parents AND LedgerEntry's own local BelongsTo FlowFields are invalidated on save().
$entry->customer()->associate($newCustomer)->save();
$entry->customer()->dissociate()->save();
// Manual flush is only needed if $newCustomer itself is edited directly (for example, renaming customer->name).

// MorphTo: move a polymorphic comment from Post to Video, then detach it.
// Both Post and Video AND Comment's own local MorphTo FlowFields are invalidated on save().
$comment->commentable()->associate($video)->save();
$comment->commentable()->dissociate()->save();
// Manual flush is only needed if $video itself is edited directly (for example, renaming video->title).

// Persisted model instance ($entry->exists === true):
// Laravel calls syncChanges() before firing updated, so invalidation is automatic.
// Note: incrementEach()/decrementEach() require Model::incrementEach() (Laravel 13.x).
$entry->increment('amount', 25);
$entry->decrement('amount', 5);
$entry->incrementEach(['amount' => 10, 'quantity' => 2]);

// Query-builder increment bypasses model events: record affected parent IDs explicitly.
FlowFieldBatch::defer(function () use ($customerId): void {
    LedgerEntry::query()
        ->where('customer_id', $customerId)
        ->increment('amount', 10);

    FlowFieldBatch::record(Customer::class, $customerId);
});
```

## Batch Deferral and Mass Query Invalidations (`FlowFieldBatch`)

Because `Model::insert()`, `where()->update()`, `where()->delete()`, and raw SQL bypass Eloquent model events, use `FlowFieldBatch::defer()` or `FlowFieldCache::invalidateMany()` when bulk-writing:

```php
use Illuminate\Support\Facades\DB;
use Schtzie\FlowField\Support\FlowFieldBatch;

// Deduplicate event-driven invalidations during bulk Eloquent writes
FlowFieldBatch::defer(function (): void {
    foreach ($rows as $row) {
        OrderLine::create($row);
    }
});

// Manually record affected parents after mass query builder or raw SQL updates
// so invalidations stay deferred until the batch exits and the transaction commits.
FlowFieldBatch::defer(function () use ($customerIds): void {
    DB::table('ledger_entries')
        ->whereIn('customer_id', $customerIds)
        ->update(['type' => 'archived']);

    foreach ($customerIds as $customerId) {
        FlowFieldBatch::record(Customer::class, $customerId);
    }
});

// Idempotent ETL / sync upsert: collect parent IDs from the payload
// instead of running an extra SELECT before upsert(), and defer invalidation
// until after commit (or wrap FlowFieldCache::invalidateMany() in DB::afterCommit()).
$affectedOrderIds = array_values(array_unique(array_column($rows, 'order_id')));

DB::transaction(function () use ($rows, $affectedOrderIds): void {
    FlowFieldBatch::defer(function () use ($rows, $affectedOrderIds): void {
        OrderLine::upsert($rows, ['external_id'], ['amount', 'status']);

        foreach ($affectedOrderIds as $orderId) {
            FlowFieldBatch::record(Order::class, $orderId);
        }
    });
});
```

- **Column-scoped, JSON-path, and filtered-relation selective invalidation**: updates that touch only columns absent from the target model's FlowField definitions (including `where` keys, non-`*` aggregated columns, `distinct` columns, and `ofMany` ordering columns) skip invalidation on that target while still propagating to ancestors if the target uses `InvalidatesFlowFields`. Table-qualified column names (e.g. `entries.amount`) and JSON selectors (e.g. `meta->nested.key` or `entries.meta->nested.key`) normalize to their base column name (`amount`, `meta`) before comparison. When a target's relationship method itself declares base `where` clauses (for example, `->where('status', 'posted')`), FlowField detects those base wheres (memoized per class and relation) and conservatively marks that FlowField affected on update for any method (including unfiltered `count('*')`, `exists`, and `doesnt_exist`) because an update can flip relation membership. Unfiltered `count`, `exists`, and `doesnt_exist` fields over `'*'` on relations without base wheres skip updates. On a non-pointer Eloquent update outside `FlowFieldBatch::defer()`, only affected fields are invalidated (and re-warmed when `auto_warm` is enabled). When `auto_warm` is off, multi-hop propagation selects only primary key and foreign/morph pointer columns instead of `SELECT *`.
- **Batch flush scope, pure-relay propagation, and cross-connection resolution**: `FlowFieldBatch::record()` and `FlowFieldBatch::recordMany()` accept both `HasFlowFields` models and pure-relay `InvalidatesFlowFields` models (propagating ancestor targets both inside and outside `defer()`, up to `max_invalidation_depth`), deduplicating by `(class, connection, id)` without per-field lists. Inside `defer()`, `FlowFieldBatch::claimPropagation()` tracks the minimum visited depth per `(class, connection, id)` across the entire scope so repeated child writes avoid redundant ancestor pointer queries while still re-walking if a later path reaches the same node at a strictly shallower depth. `FlowFieldBatch::flushPending()` resolves each model's effective connection (`$connection ?? model default ?? config('database.default')`), groups entries by `(db, class, connection)`, registers one `afterCommit()` callback per group, invalidates via `FlowFieldCache::invalidateMany()`, short-circuits `auto_warm` if invalidation failed under `fail_open`, and otherwise loads parents on the target connection (`$modelClass::on($connection)`) in chunked `whereIn()` batches (`200` per batch) + `FlowFieldCache::warmBatch()`.
- **Exception preservation in `defer()`**: if the `defer()` callback throws, `finally` still resets batch depth and flushes pending invalidations; if flushing also throws while unwinding a callback exception, `FlowFieldBatch` catches and logs the flush failure via `Log::warning()` (redacting `QueryException` messages to SQLSTATE only and capping other messages at `256` bytes) so the original callback exception is never masked.
- **Soft-deleted intermediate propagation**: `loadParentForPropagation()` removes `SoftDeletingScope` for pointer-only multi-hop traversal (never used during `auto_warm` parent loading), so invalidations continue to ancestors when an intermediate parent is soft-deleted without re-warming the deleted model.
- **Trait lookup caching**: `InvalidatesFlowFields::usesInvalidatesFlowFields()` delegates to `FlowFieldCache::usesInvalidatesFlowFields()`, which is cleared by `FlowFieldCache::resetMemoizedState()` and kept warm by `flushL1()`.
- **Foreign key reassignment**: moving a child record to another parent bypasses column-diff filtering and invalidates both the old and new parent after commit.

## Pivot Invalidation

For standard many-to-many pivots (without `->using(CustomPivot::class)`), Eloquent's `attach()`, `detach()`, `sync()`, `toggle()`, and `updateExistingPivot()` write directly to the pivot table and bypass model events (`created`, `updated`, `deleted`), so `InvalidatesFlowFields` does not fire automatically.

Wrap standard pivot mutations in `FlowFieldBatch::defer()` with `FlowFieldBatch::record()` to deduplicate invalidations and execute them after commit, or call `FlowFieldCache::invalidateMany()` directly after the pivot operation:

```php
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;

// Option 1: defer and deduplicate invalidations until the batch completes and commits
FlowFieldBatch::defer(function () use ($post, $tagIds): void {
    $changes = $post->tags()->sync($tagIds);

    $affectedTagIds = array_merge(
        $changes['attached'],
        $changes['detached'],
        $changes['updated'],
    );

    FlowFieldBatch::record(Post::class, $post->id);

    foreach ($affectedTagIds as $tagId) {
        FlowFieldBatch::record(Tag::class, $tagId);
    }
});

// Option 2: invalidate immediately after sync()
$changes = $post->tags()->sync($tagIds);
$affectedTagIds = array_merge($changes['attached'], $changes['detached'], $changes['updated']);

FlowFieldCache::invalidate(Post::class, $post->id);
FlowFieldCache::invalidateMany(Tag::class, $affectedTagIds);
```

As an alternative, attach a custom `Pivot` or `MorphPivot` model with `->using(...)` and add `InvalidatesFlowFields` to that pivot model. When `->using(...)` is configured, Laravel invokes `$pivot->save()` and `$pivot->delete()` per row during `attach()`, `detach()`, `updateExistingPivot()`, `sync()`, and `toggle()`, firing `created`, `updated` (when dirty), and `deleted` automatically. Wrap bulk `sync()` or `toggle()` operations in `FlowFieldBatch::defer()` to deduplicate invalidations. Without `->using(...)`, pivot calls bypass model events and require the explicit invalidation patterns above.

```php
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Schtzie\FlowField\Support\FlowFieldBatch;

/**
 * Custom Pivot with an auto-incrementing id column.
 * Set $incrementing = true only when the pivot table has an id primary key column.
 * Role::class only needs to be listed when Role uses HasFlowFields.
 * Fires created, updated (when dirty), and deleted on attach/updateExistingPivot/detach/sync.
 */
class RoleUserPivot extends Pivot
{
    use InvalidatesFlowFields;

    public $incrementing = true;

    protected $table = 'role_user';

    protected array $flowFieldTargets = [
        User::class => 'user_id',
        Role::class => 'role_id',
    ];
}

/**
 * Custom MorphPivot (works even without an id primary key column).
 * Declares both the tag FK and the polymorphic parent target.
 */
class TaggablePivot extends MorphPivot
{
    use InvalidatesFlowFields;

    protected $table = 'taggables';

    protected array $flowFieldTargets = [
        Tag::class => 'tag_id',
    ];

    protected array $morphFlowFieldTargets = ['taggable'];
}

// Inside your User model:
class User extends Model
{
    use HasFlowFields;

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)
            ->using(RoleUserPivot::class)
            ->withPivot('weight')
            ->withTimestamps();
    }
}

// Inside your Post model:
class Post extends Model
{
    use HasFlowFields;

    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')
            ->using(TaggablePivot::class)
            ->withPivot('score')
            ->withTimestamps();
    }
}

// Single-row writes invalidate automatically; wrap bulk sync()/toggle() in defer():
$user->roles()->attach($roleId, ['weight' => 5]);
$user->roles()->updateExistingPivot($roleId, ['weight' => 10]);

FlowFieldBatch::defer(function () use ($post, $tagIds): void {
    $post->tags()->sync($tagIds);
});
```

---

Previous: [Queries and API Resources](queries-and-api-resources.md) · Next: [Configuration and Octane](configuration-and-octane.md)
