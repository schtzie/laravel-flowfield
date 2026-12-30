← Back to [README](../README.md) · [Docs Index](README.md)

# Queries and API Resources

Precompute FlowFields across collections with `withFlowFields()`, sort results with `orderByFlowField()`, and expose metrics safely inside Laravel `JsonResource` classes.

## Eager Computation (`withFlowFields`)

Precompute FlowFields across a query result before iterating models or returning an API collection:

```php
$customers = Customer::withFlowFields('balance', 'entry_count')->get();
$customers = Customer::withFlowFields()->get();

foreach ($customers as $customer) {
    echo $customer->balance;     // cache hit (unless ttl is 0)
    echo $customer->entry_count; // cache hit (unless ttl is 0)
}
```

On Laravel 11+, `withFlowFields()` uses `Builder::afterQuery()` and delegates to `FlowFieldCache::warmBatch()`, which collapses compatible aggregates across all 11 Eloquent relationship types (`HasOneOrMany`, `MorphOneOrMany`, `BelongsTo`, `MorphTo` per resolved morph type, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough`) sharing the same `(relation, where)` into grouped `WHERE key IN (...) GROUP BY key` queries. `calculateBatch()` also batches two lookup patterns automatically:

- **`HasOneOrMany` / `MorphOneOrMany` `ofMany` lookups**: batched via `ROW_NUMBER() OVER (PARTITION BY fk ORDER BY ...)` with portable `NULLS LAST` ordering (and `WHERE order_col IS NOT NULL` for non-`'latest'`/`'oldest'` selectors). FlowField checks database driver and server version proactively without running a probe query (avoiding PostgreSQL `25P02` aborted transactions): window batching runs on PostgreSQL, MySQL `>= 8.0.0`, MariaDB `>= 10.2.0`, SQLite `>= 3.25.0`, and SQL Server `>= 9.0`, and falls back automatically to per-model `calculateMany()` on older versions, unsupported drivers, `column: '*'`, or relations whose base query uses `limit`, `offset`, `groups`, `havings`, `unions`, or `distinct`.
- **`BelongsTo` (non-`MorphTo`) plain `lookup` fields**: batched via chunked `WHERE owner_key IN (...)` queries when `column !== '*'`.
- **Other plain `lookup` fields** (such as `HasOne`/`HasMany` without `ofMany`, `MorphTo`, `BelongsToMany`, `HasOneThrough`, or `column: '*'`): fall back to per-model `FlowFieldCalculator::calculateMany()`.

Across all batched queries, `FlowFieldCalculator` chunks `whereIn()` lists to `500` deduplicated keys per query (preserving native `int` vs `string` binding types), calls `->reorder()` before aggregates so relation default `orderBy` clauses never break strict SQL `GROUP BY`, qualifies aggregate columns against the related table, and validates `MorphTo` targets as concrete `Model` subclasses while honoring `Relation::enforceMorphMap()`.

On Laravel 10 (where `afterQuery()` does not exist), `withFlowFields()` falls back to a single guarded `retrieved` listener registered once per dispatcher and model class (calling `calcFlowFields()` per model for `withFlowFields()`, or `warmBatch([$model], ..., true)` when `withFlowFieldsIfMissing()` is used).

Rules to keep in mind when calling `withFlowFields()`:

- Both `withFlowFields()` (`warmBatch(..., false)`) and `calcFlowFields()` always recompute SQL and overwrite cache entries. Use `withFlowFieldsIfMissing()` (which calls `warmBatch(..., true)` using PSR-16 `getMultiple()`) when you want to keep already-warm L1/L2 entries (including `0` and `false`) without executing SQL for them, or omit `withFlowFields()` entirely on warm lists.
- On Laravel 10, the `retrieved` fallback stays armed on the dispatcher for subsequent queries on that model class until `FlowFieldCache::clearPendingRetrievedFallbacks()` (or Octane's `ResetFlowFieldState`) runs. Call `clearPendingRetrievedFallbacks()` before later queries in the same request when you do not want those queries to re-run `calcFlowFields()`.
- Fields whose resolved TTL is `0` (via `#[FlowField(ttl: 0)]` or `config('flowfield.cache.ttl') = 0` without a positive field override) are skipped by `withFlowFields()` and `calcFlowFields()` and execute live SQL on every access.

## Sorting by FlowField (`orderByFlowField`)

Sort query results using a correlated subquery (default) or an opt-in derived-table `LEFT JOIN ... GROUP BY`:

```php
// Uses attribute orderByStrategy, or falls back to config('flowfield.order_by_strategy', 'subquery')
$customers = Customer::orderByFlowField('balance', 'desc')->get();

// Override the strategy for a single query (3rd argument: 'subquery' | 'join' | null)
$customers = Customer::where('active', true)
    ->orderByFlowField('entry_count', 'desc', 'join')
    ->paginate(25);
```

Strategy resolution precedence:

1. **Scope argument** (`orderByFlowField($field, $direction, $orderByStrategy)`)
2. **Attribute parameter** (`#[FlowField(..., orderByStrategy: 'join')]`)
3. **Global config** (`config('flowfield.order_by_strategy')`, defaulting to `'subquery'` when unset or `null`)

Validation and fallback rules:

| Case | Behavior |
|---|---|
| Invalid value or typo (for example, `'joiin'`, `''`, or non-string config) | Throws `InvalidArgumentException` from the attribute definition, scope argument, or global config |
| Global config `'join'` on non-join fields (`lookup` and `ofMany`) | Falls back silently to `'subquery'` so one global setting works across all models (all 9 relations supported by `orderByFlowField()` accept `'join'`; `BelongsTo` and `MorphTo` batch in `calculateBatch()` but throw in `orderByFlowField()`) |
| Explicit attribute or scope `'join'` on `lookup`, `ofMany`, or unsupported aggregate methods | Throws `InvalidArgumentException` (`FlowFieldDefinition::__construct()` rejects attribute-level `'join'` on `lookup`, `ofMany`, or any method outside `['sum', 'count', 'avg', 'average', 'min', 'max', 'exists', 'doesnt_exist']`; `orderByFlowField()` rejects scope-level `'join'`) |

Additional sorting details:

- Supports `HasOneOrMany` (including `MorphOneOrMany` and self-referencing relations), `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` (via Eloquent's `getRelationExistenceQuery()`).
- Supports `sum`, `count`, `avg`, `average`, `min`, `max`, `exists`, `doesnt_exist` (with 0-row parents sorting as `1`), `distinct: true` on `count`/`sum`/`avg`/`average` (ignoring `distinct` when `column` is `'*'`), and `lookup` / `ofMany`.
- With `'join'` (on `HasOneOrMany`, `MorphOneOrMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` aggregates without `ofMany`), 0-row parents sort as `0` for `sum`, `count`, and `exists`, `1` for `doesnt_exist`, and SQL `NULL` for `avg`, `average`, `min`, and `max`. Chaining multiple `orderByFlowField(..., 'join')` calls on the same query assigns unique derived-table aliases (`__ff_agg`, `__ff_agg_2`, ...) automatically and qualifies `SELECT {parentTable}.*` when columns are `null` or `['*']`. Both `'subquery'` and `'join'` validate direction strictly (`'asc'` or `'desc'`, case-insensitive) and throw `InvalidArgumentException` otherwise.
- Calls `->reorder()` before aggregates and `ofMany` ordering so relation methods with default `orderBy` clauses do not break strict SQL or conflict with `ofMany` ordering.
- On the `20,046,720`-row `medium` benchmark (`v1.2.0`, `concurrency = 1`, sequential single-process CLI), winner selection depends on host RAM/CPU and engine: on the `8`-core / `5.9 GB` container, PostgreSQL `18.6` ran `'join'` faster on `sum` (`2.15x`) and `doesnt_exist` (`1.61x`) while `'subquery'` ran faster on `distinct_sum`; on the `2` vCPU / `1.94 GB` Linux VPS, PostgreSQL `18.7` ran `'subquery'` faster on all three, while MariaDB `13.0.2` ran `'join'` faster on `doesnt_exist` (`1.87x`) and `distinct_sum` (`1.16x`). SQLite ran `'subquery'` faster on both hosts. Using `orderByStrategy` per field lets you pick the faster strategy for each metric on your target hardware.
- Supports `lookup` (and `ofMany`) via a correlated `LIMIT 1` / `ORDER BY ... LIMIT 1` subquery. Add a composite index on `(foreign_key, order_column, primary_key)` for large tables.
- Preserves base constraints from the relationship query and applies the FlowField's `where` conditions.
- Constrains morph type automatically for `morphMany`, `morphOne`, `morphToMany`, and `morphedByMany` relations.
- For self-referencing `HasOneOrMany` subqueries (`relatedTable === parentTable`), aliases the subquery table as `ff_{table}`, rewrites base relation `where` clauses (including nested and column wheres) and FlowField `where` keys (including JSON `col->path` selectors) to target `ff_{table}`, and replaces `SoftDeletingScope` with an explicit aliased `whereNull("ff_{table}.deleted_at")` unless `SoftDeletingScope` was removed on the relation.
- Validates column and table identifier segments and wraps non-`*` names with the query grammar.
- Leaves the query unchanged when the given field name is not declared on the model (still validating an explicit `$orderByStrategy` argument first).
- Throws `InvalidArgumentException` for wildcard `lookup` columns, unsupported methods, invalid identifiers, invalid strategy values, explicit `'join'` on unsupported fields/relations, or unsupported relations (`BelongsTo` and `MorphTo`).

## API Resources

FlowFields are not appended to `toArray()` or `toJson()`, and the package ships no `JsonResource` subclass. Read FlowFields explicitly inside Laravel's `JsonResource` (via direct properties or `getFlowFieldValues()`), and preload them with `withFlowFields()` or `FlowFieldCache::warmBatch()` on collections to avoid N+1 queries.

### Basic `JsonResource` Example

This resource reads cached FlowFields in a single `getFlowFieldValues()` call, casts `DECIMAL` aggregate strings to floats while preserving `null` on empty averages, and keeps `count` (`int`), `exists`/`doesnt_exist` (`bool`), and `lookup` (`string|null`) types explicit in the JSON payload:

```php
<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Customer
 */
class CustomerResource extends JsonResource
{
    /**
     * Transform the customer model into a JSON-ready array with FlowField metrics.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $metrics = $this->getFlowFieldValues(
            'balance',
            'entry_count',
            'has_entries',
            'has_no_entries',
            'average_entry_amount',
            'latest_entry_type',
        );

        return [
            'id' => $this->id,
            'name' => $this->name,
            'metrics' => [
                'balance' => (float) $metrics['balance'],
                'entry_count' => $metrics['entry_count'],
                'has_entries' => $metrics['has_entries'],
                'has_no_entries' => $metrics['has_no_entries'],
                'average_entry_amount' => $metrics['average_entry_amount'] !== null
                    ? (float) $metrics['average_entry_amount']
                    : null,
                'latest_entry_type' => $metrics['latest_entry_type'],
            ],
        ];
    }
}
```

Use it directly for single-model responses. `getFlowFieldValues()` calls `FlowFieldCache::rememberMany()`, which fetches root and entity epochs in one `getMultiple()` call, reads all cacheable field keys in one `getMultiple()` call, computes misses in one coalesced `calculateMany()` query, and writes misses via TTL-grouped `putMany()`. Repeated requests hit L1/L2 cache instead of re-running aggregate SQL:

```php
public function show(Customer $customer): CustomerResource
{
    return new CustomerResource($customer);
}
```

### Collections and Pagination

Preload FlowFields on the query before wrapping the result with `Resource::collection()`:

```php
public function index()
{
    $customers = Customer::query()
        ->where('active', true)
        ->withFlowFields('balance', 'entry_count', 'has_entries')
        ->orderByFlowField('balance', 'desc')
        ->paginate(25);

    return CustomerResource::collection($customers);
}
```

On Laravel 11+, `withFlowFields()` calls `FlowFieldCache::warmBatch()` via `Builder::afterQuery()`, running one grouped `GROUP BY` query per compatible `(relation, where)` signature and populating the in-request L1 cache (when `l1_cache` is enabled and within `l1_max_entries`) so each `toArray()` reads with zero extra SQL or L2 round-trips (when `l1_cache` is `false`, reads hit the L2 cache store with zero SQL). If you already hold a collection or paginator in memory, call `FlowFieldCache::warmBatch($customers, ['balance', 'entry_count'])` (or pass `$paginator->items()` / `$paginator->getCollection()` for paginators) before returning the resource collection.

Because `withFlowFields()` warms **L1** (in-request PHP array) and **L2** caches rather than populating `$model->attributes` or `$model->relations`, read fields inside `toArray()` either as direct properties (`HasFlowFields::getAttribute()` -> `FlowFieldCache::remember()`) or with `getFlowFieldValues()` (`FlowFieldCache::rememberMany()`). Both hit L1 when `l1_cache` is enabled and the entry has not expired or been evicted by `l1_max_entries`, or L2 otherwise, with zero extra SQL when `ttl !== 0`:

```php
<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Customer
 */
class CustomerResource extends JsonResource
{
    /**
     * Read FlowFields warmed by query-level withFlowFields() as direct properties.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'balance' => (float) $this->balance,
            'entry_count' => $this->entry_count,
            'has_entries' => $this->has_entries,
            'average_entry_amount' => $this->average_entry_amount !== null
                ? (float) $this->average_entry_amount
                : null,
        ];
    }
}
```

Use `$this->getFlowFieldValues('balance', 'entry_count', 'has_entries', 'average_entry_amount')` (as shown in [Basic `JsonResource` Example](#basic-jsonresource-example)) when you want all metrics returned as one associative array. Do not add a `collection()` override calling `FlowFieldCache::warmBatch()` on the same endpoint as `withFlowFields()`, or the grouped warm query will run twice.

If a `JsonResource` class is returned from endpoints that pass already-loaded collections or paginators (without `withFlowFields()`), override `collection()` directly on the resource instead so batch warming happens automatically:

```php
<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Schtzie\FlowField\Support\FlowFieldCache;

class CustomerResource extends JsonResource
{
    private const COLLECTION_METRICS = [
        'balance',
        'entry_count',
        'has_entries',
        'has_no_entries',
        'average_entry_amount',
        'latest_entry_type',
    ];

    /**
     * Warm FlowFields in bulk before returning a resource collection or paginator.
     *
     * Use either this override or query-level withFlowFields(), not both on the
     * same endpoint, to avoid running the grouped warm query twice.
     */
    public static function collection($resource)
    {
        $items = is_object($resource) && method_exists($resource, 'getCollection')
            ? $resource->getCollection()
            : $resource;

        if (is_iterable($items)) {
            FlowFieldCache::warmBatch($items, self::COLLECTION_METRICS);
        }

        return parent::collection($resource);
    }

    /**
     * Transform the customer model into a JSON-ready array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $metrics = $this->getFlowFieldValues(...self::COLLECTION_METRICS);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'metrics' => [
                'balance' => (float) $metrics['balance'],
                'entry_count' => $metrics['entry_count'],
                'has_entries' => $metrics['has_entries'],
                'has_no_entries' => $metrics['has_no_entries'],
                'average_entry_amount' => $metrics['average_entry_amount'] !== null
                    ? (float) $metrics['average_entry_amount']
                    : null,
                'latest_entry_type' => $metrics['latest_entry_type'],
            ],
        ];
    }
}
```

When using a custom `ResourceCollection` subclass instead, unwrap each item's underlying model before calling `FlowFieldCache::warmBatch()`, because `$this->collection` holds `JsonResource` wrappers rather than Eloquent `Model` instances (and `warmBatch()` skips non-`Model` items):

```php
$models = $this->collection->map(
    fn ($item) => $item instanceof JsonResource ? $item->resource : $item,
);

FlowFieldCache::warmBatch($models, ['balance', 'entry_count']);
```

`method_exists($resource, 'getCollection')` handles `LengthAwarePaginator`, `Paginator`, and `CursorPaginator` as well as plain `Collection` and array inputs.

### Optional Request-Driven Fields

Filter requested field names through an allowlist so callers can opt into metrics without exposing arbitrary attributes or computing unused fields:

```php
class CustomerResource extends JsonResource
{
    private const ALLOWED_METRICS = ['balance', 'entry_count', 'has_entries', 'latest_entry_type'];

    public function toArray(Request $request): array
    {
        $requested = array_values(array_intersect(
            explode(',', (string) $request->query('metrics', '')),
            self::ALLOWED_METRICS,
        ));

        return [
            'id' => $this->id,
            'name' => $this->name,
            $this->mergeWhen(
                ! empty($requested),
                fn () => $this->getFlowFieldValues(...$requested),
            ),
        ];
    }
}
```

For list endpoints, apply the same allowlist in the controller and pass `$requested` to `->withFlowFields(...$requested)` before rendering the collection.

### Serialization Notes

- **`DECIMAL` values**: PDO may return `sum`, `avg`, `min`, and `max` as numeric strings (for example, `'1250.75'`) and `0` when empty. Cast explicitly in `toArray()` when strict JSON numeric types are required (preserving `null` for `avg`, `average`, `min`, and `max`).
- **Boolean and count fields**: `count` returns `int`; `exists` and `doesnt_exist` return `bool`.
- **Empty results (`0`, `false`, `null`)**: `0` and `false` are cached as hits in both L1 and L2 via an internal miss sentinel. Because `FlowFieldCache::put()` stores raw `null` and Laravel's `Repository::get()` treats `null` as a cache miss, `null` results (for example, empty `avg`/`min`/`max`/`lookup`) are L1 hits within the same request when `l1_cache` is enabled, but re-query SQL on L2 reads across requests.
- **Not stored in `$attributes` or `$relations`**: do not use `$this->attributes['balance']` or `$this->whenLoaded('balance')`. Read fields via `$this->balance` or `$this->getFlowFieldValues(...)`.
- **`ttl: 0` fields**: always query the database on every access, including after `withFlowFields()`. Avoid putting `ttl: 0` fields on large list endpoints.
- **Octane and queue workers**: `ResetFlowFieldState` auto-registers when `laravel/octane` is installed and on Laravel Queue lifecycle events (`Looping`, `JobProcessing`, `JobProcessed`, `JobFailed`, `JobExceptionOccurred`) to clear L1 cache, pending Laravel 10 `retrieved` fallbacks, and (outside sync queues and active `defer()` scopes) buffered batches per operation or job. On Swoole coroutine mode, set `FLOWFIELD_L1_CACHE=false`; reads then hit Redis L2 instead of SQL.

---

Previous: [Attributes and Filtering](attributes-and-filtering.md) · Next: [Relationships and Invalidation](relationships-and-invalidation.md)
