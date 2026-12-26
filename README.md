# Laravel FlowField

[![Latest Version on Packagist](https://img.shields.io/packagist/v/schtzie/laravel-flowfield.svg?style=flat-square)](https://packagist.org/packages/schtzie/laravel-flowfield)
[![Total Downloads](https://img.shields.io/packagist/dt/schtzie/laravel-flowfield.svg?style=flat-square)](https://packagist.org/packages/schtzie/laravel-flowfield)
[![PHP Version](https://img.shields.io/packagist/php-v/schtzie/laravel-flowfield.svg?style=flat-square)](https://packagist.org/packages/schtzie/laravel-flowfield)
[![License](https://img.shields.io/packagist/l/schtzie/laravel-flowfield.svg?style=flat-square)](LICENSE.md)
[![Tests](https://img.shields.io/github/actions/workflow/status/schtzie/laravel-flowfield/tests.yml?style=flat-square&label=tests)](https://github.com/schtzie/laravel-flowfield/actions/workflows/tests.yml)

Cache-backed aggregate and lookup fields for Laravel Eloquent, declared with PHP 8.1 attributes and invalidated on model events.

Laravel FlowField lets you define virtual `sum`, `count`, `avg`, `average` (alias for `avg`), `min`, `max`, `exists`, `doesnt_exist`, and `lookup` fields on Eloquent models without adding denormalized columns. Values are computed from Eloquent relationships (including `hasMany`, `hasOne`, `morphMany`, `morphOne`, `belongsToMany`, `morphToMany`, `morphedByMany`, `hasManyThrough`, `hasOneThrough`, `belongsTo`, and `morphTo`), stored in your configured Laravel cache store, and invalidated after commit when related source models are created, updated, deleted, or restored. Use `ttl: 0` when a field must bypass cache and query the database on every read, or `orderByFlowField()` to sort with a correlated subquery or opt-in join.

[Quick Start](#quick-start) · [Attribute Reference](#the-flowfield-attribute-reference) · [Filtering](#filtering) · [API Resources](#api-resources) · [Relationships](#relationship-support-matrix) · [Pivot Invalidation](#pivot-invalidation) · [Configuration](#configuration) · [Artisan](#artisan-commands) · [Benchmarks](#benchmarks) · [Testing](#testing-and-code-style)

## Why This Package?

When a `Customer` model needs a balance (the sum of ledger entries) or an `Item` needs `inventory_quantity` (the sum of stock movements), you usually choose between running the aggregate query on every read or maintaining a denormalized column that can drift out of sync.

In the late 1980s, PC&C (later Navision, now Microsoft Dynamics 365 Business Central) introduced **FlowFields**: virtual fields that compute aggregates on demand without storing the result in the main table. Navision defined seven FlowField types (Sum, Count, Average, Min, Max, Exist, and Lookup) and backed Sum fields with **SIFT** (Sum Index Field Technology).

This package adapts that model to Laravel using your configured cache store (Redis or Memcached recommended) as the read layer, PHP 8.1 attributes for declarations, and Eloquent model events for invalidation.

## Architecture

```mermaid
flowchart LR
    subgraph Model["Parent Model (HasFlowFields)"]
        Attr["#[FlowField] method"]
        Read["$model->field / getFlowFieldValues()"]
        Def["FlowFieldDefinition"]
        Scope["scopeWithFlowFields() / scopeOrderByFlowField()"]
    end

    subgraph Runtime["Core Support"]
        Cache["FlowFieldCache (connection-scoped keys, root + entity tags)"]
        Calc["FlowFieldCalculator (aggregates, lookup, ofMany)"]
    end

    subgraph Source["Child Model (InvalidatesFlowFields)"]
        Events["created / updated / deleted / restored"]
        Commit["DB::afterCommit() + morphMap resolution"]
        Filter["Column-diff check ($flowFieldTargets & $morphFlowFieldTargets)"]
    end

    subgraph CLI["Artisan Commands"]
        Warm["flowfield:warm"]
        Flush["flowfield:flush"]
    end

    Store[("Laravel Cache Store")]
    DB[("Database")]

    Attr --> Def
    Read --> Cache
    Cache -- "cache hit (ttl != 0)" --> Read
    Cache -- "miss or ttl = 0" --> Calc
    Calc --> DB
    Calc --> Cache
    Cache <--> Store
    Scope --> Calc
    Scope --> DB
    Events --> Filter
    Filter --> Commit
    Commit -- "invalidateAll() (+ warm if auto_warm)" --> Cache
    Warm --> Cache
    Flush --> Cache
```

## Capabilities

| Capability | Implementation | Notes |
|---|---|---|
| Field methods | `sum`, `count`, `avg`, `average`, `min`, `max`, `exists`, `doesnt_exist`, `lookup` | Declared via `#[FlowField]` on `protected` or `public` model methods. `average` is an alias for `avg`. |
| Inline `ofMany` lookup | `latest`, `oldest`, `max`, `min`, `['col', 'agg']` | `lookup` on `HasOneOrMany` and `MorphOneOrMany` relations. Base constraints and `where` apply inside the selection query. |
| Polymorphic relations | `morphMany`, `morphOne`, `morphToMany`, `morphedByMany`, `morphTo`, `$morphFlowFieldTargets` | `$morphFlowFieldTargets` supports `'commentable'` and `['type' => ..., 'id' => ...]`, resolves `Relation::morphMap()` aliases, and invalidates old and new parents on reassignment. |
| `where` filters | Equality, `null` (`IS NULL`), array (`whereIn`), `>`, `<`, `>=`, `<=`, `!=`, `<>`, `like`, `between`, `not_between`, `not_in`, `not_null`, `date` | Combined with `AND`. Operator names are matched case-insensitively with arity checks. |
| Distinct aggregates | `distinct: true` | Applies to `count`, `sum`, `avg`, and `average` (for `sum`, `avg`, and `average`, requires `column !== '*'`). |
| Cache control | `ttl` override, `ttl: 0` no-cache, `cacheKey` suffix, `tag_based` config | Keys are `{prefix}:{connection}:{table}:{id}:{field}` with `:` percent-encoded. Tagged writes attach both a root tag and an entity tag. |
| Transaction-safe invalidation | `InvalidatesFlowFields` hooks `created`, `updated`, `deleted`, `restored` | Defers invalidation and optional selective `auto_warm` via `DB::afterCommit()`. Only invalidates and re-warms fields affected by changed columns, and loads only pointer columns on multi-hop propagation when `auto_warm` is off. |
| Bulk and manual API | `getFlowFieldValues()`, `calcFlowFields()`, `flushFlowFields()`, `getFlowFieldDefinitions()` | `calcFlowFields()` coalesces compatible aggregates sharing `(relation, where)` via `FlowFieldCalculator::calculateMany()`. `getFlowFieldDefinitions()` is callable statically or on an instance. |
| Query scopes | `withFlowFields()`, `orderByFlowField()` | `withFlowFields()` batches `HasOneOrMany`, `MorphOneOrMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` aggregates via `GROUP BY` (`warmBatch()`) on Laravel 11+, and uses a single guarded `retrieved` fallback per dispatcher on Laravel 10. `orderByFlowField()` supports `HasOneOrMany`, `MorphOneOrMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, `HasOneThrough`, `lookup` / `ofMany`, and opt-in `order_by_strategy: 'join'` for `HasOneOrMany` / `MorphOneOrMany` aggregates. |
| Artisan commands | `flowfield:warm`, `flowfield:flush` | Scan `app/Models` (`App\Models\*`) via `chunkById(200)`. `flowfield:warm` batches aggregates with `warmBatch()`. Both support `--id=0` and reject `--id` without a model argument. |

## Requirements

- PHP 8.1 or higher
- Laravel 10, 11, 12, or 13

## Installation

```bash
composer require schtzie/laravel-flowfield
```

Optionally publish the configuration file:

```bash
php artisan vendor:publish --tag=flowfield-config
```

## Quick Start

### 1. Define FlowFields on Your Parent Model

Add the `HasFlowFields` trait and attach `#[FlowField]` to `protected` or `public` methods on the model. `HasFlowFields` intercepts attribute access in `getAttribute()` using `Str::snake()` of the method name, so stub `Attribute` callbacks are not invoked:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Concerns\HasFlowFields;

class Customer extends Model
{
    use HasFlowFields;

    public function ledgerEntries()
    {
        return $this->hasMany(CustomerLedgerEntry::class);
    }

    #[FlowField(method: 'sum', relation: 'ledgerEntries', column: 'amount')]
    protected function balance(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }

    #[FlowField(method: 'count', relation: 'ledgerEntries')]
    protected function entryCount(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}
```

### 2. Set Up Auto-Invalidation on Source Models

Add the `InvalidatesFlowFields` trait to models that contribute data:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;

class CustomerLedgerEntry extends Model
{
    use InvalidatesFlowFields;

    protected array $flowFieldTargets = [
        Customer::class => 'customer_id',
    ];
}
```

### 3. Use It

```php
$customer = Customer::find(1);

// First access: computes via SQL and stores the result in cache
$customer->balance; // 1250.75

// Second access: served from cache
$customer->balance; // 1250.75

// Create a new entry: cache is invalidated after the transaction commits
CustomerLedgerEntry::create(['customer_id' => 1, 'amount' => 500]);

// Next access: recalculates from SQL and caches the new value
$customer->balance; // 1750.75
```

## Usage

### The `#[FlowField]` Attribute Reference

`#[FlowField]` is non-repeatable and targets methods (`Attribute::TARGET_METHOD`).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `method` | `string` | *(required)* | `sum`, `count`, `avg`, `average` (alias for `avg`), `min`, `max`, `exists`, `doesnt_exist`, or `lookup` |
| `relation` | `string` | *(required)* | Name of the Eloquent relationship method |
| `column` | `string` | `'*'` | Column to aggregate or fetch |
| `where` | `array` | `[]` | Filter conditions (see [Filtering](#filtering)) |
| `ttl` | `?int` | `null` | Cache TTL override in seconds; `0` disables caching |
| `cacheKey` | `?string` | `null` | Custom cache key suffix |
| `distinct` | `bool` | `false` | Apply `DISTINCT` to `count`, `sum`, `avg`, and `average` (`sum`, `avg`, and `average` require `column !== '*'`) |
| `ofMany` | `string\|array\|null` | `null` | One-of-many selector for `lookup` fields |

### Aggregate Methods

All seven Navision FlowField types are supported, along with `doesnt_exist` and the `average` alias for `avg`:

```php
// Sum: add up all values
#[FlowField(method: 'sum', relation: 'entries', column: 'amount')]
protected function balance(): Attribute { ... }

// Count: number of related records
#[FlowField(method: 'count', relation: 'entries')]
protected function entryCount(): Attribute { ... }

// Average ('average' is an alias for 'avg')
#[FlowField(method: 'avg', relation: 'entries', column: 'amount')]
protected function averageAmount(): Attribute { ... }

#[FlowField(method: 'average', relation: 'entries', column: 'amount')]
protected function avgAliasAmount(): Attribute { ... }

// Minimum
#[FlowField(method: 'min', relation: 'entries', column: 'amount')]
protected function minAmount(): Attribute { ... }

// Maximum
#[FlowField(method: 'max', relation: 'entries', column: 'amount')]
protected function maxAmount(): Attribute { ... }

// Exists: true when at least one related record matches
#[FlowField(method: 'exists', relation: 'entries')]
protected function hasEntries(): Attribute { ... }

// Doesnt exist: true when no related records match
#[FlowField(method: 'doesnt_exist', relation: 'entries')]
protected function hasNoEntries(): Attribute { ... }

// Lookup: fetch a single column value from a related record
#[FlowField(method: 'lookup', relation: 'latestEntry', column: 'status')]
protected function latestEntryStatus(): Attribute { ... }
```

In coalesced (`calculateMany()`) and batched (`calculateBatch()`) queries, `sum` returns `0` when no rows match, `count` returns an integer (`0` when no rows match), `exists` returns `false`, `doesnt_exist` returns `true`, and `avg`, `average`, `min`, and `max` return `null`. The `lookup` method calls `->value($column)` on the relation query and returns `null` when no related record exists.

### Lookup FlowField

The **Lookup** field fetches a single column value from a related record and caches it like other FlowFields:

```php
class Customer extends Model
{
    use HasFlowFields;

    public function latestEntry()
    {
        return $this->hasOne(LedgerEntry::class)->latestOfMany();
    }

    #[FlowField(method: 'lookup', relation: 'latestEntry', column: 'status')]
    protected function latestEntryStatus(): Attribute
    {
        return Attribute::make(get: fn () => null);
    }
}

$customer->latest_entry_status; // 'paid' | 'pending' | null
```

### One-of-Many (`ofMany`)

The `ofMany` parameter declares a one-of-many lookup without defining an extra `hasOne()->ofMany()` method on the model. It is only valid with `method: 'lookup'`.

Base constraints defined on the original relation method and filters passed via `where` are applied inside the `ofMany` subquery, so Laravel picks the best matching row instead of returning `null` when the overall latest row does not match the filter.

```php
class Customer extends Model
{
    use HasFlowFields;

    public function entries()
    {
        return $this->hasMany(LedgerEntry::class);
    }

    // Most recently created entry -> return 'status'
    #[FlowField(method: 'lookup', relation: 'entries', column: 'status', ofMany: 'latest')]
    protected function latestEntryStatus(): Attribute { ... }

    // Oldest entry -> return 'type'
    #[FlowField(method: 'lookup', relation: 'entries', column: 'type', ofMany: 'oldest')]
    protected function firstEntryType(): Attribute { ... }

    // Highest amount -> return 'amount'
    #[FlowField(method: 'lookup', relation: 'entries', column: 'amount', ofMany: 'max')]
    protected function largestEntryAmount(): Attribute { ... }

    // Lowest amount -> return 'amount'
    #[FlowField(method: 'lookup', relation: 'entries', column: 'amount', ofMany: 'min')]
    protected function smallestEntryAmount(): Attribute { ... }

    // Pick by max 'amount', return 'type'
    #[FlowField(method: 'lookup', relation: 'entries', column: 'type', ofMany: ['amount', 'max'])]
    protected function typeOfLargestEntry(): Attribute { ... }
}
```

| Value | Equivalent relation | Description |
|---|---|---|
| `'latest'` | `hasOne()->latestOfMany()` | Record with the highest primary key |
| `'oldest'` | `hasOne()->oldestOfMany()` | Record with the lowest primary key |
| `'max'` | `hasOne()->ofMany($column, 'max')` | Record with the maximum `$column` value |
| `'min'` | `hasOne()->ofMany($column, 'min')` | Record with the minimum `$column` value |
| `['col', 'agg']` | `hasOne()->ofMany($col, $agg)` | Custom aggregate column (`'min'` or `'max'`) |

`ofMany` supports both `HasOneOrMany` and polymorphic (`MorphOneOrMany`) relations (including `Relation::morphMap()` aliases).

### Filtering

All conditions in `where` are combined with `AND`.

#### Scalar equality

```php
// WHERE type = 'invoice'
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', where: ['type' => 'invoice'])]
protected function totalInvoiced(): Attribute { ... }
```

#### Array (`whereIn`)

```php
// WHERE status IN ('pending', 'processing')
#[FlowField(method: 'count', relation: 'orders', where: ['status' => ['pending', 'processing']])]
protected function openOrderCount(): Attribute { ... }
```

#### Comparison operators

```php
// WHERE amount > 0
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', where: ['amount' => ['>', 0]])]
protected function positiveBalance(): Attribute { ... }

// WHERE amount >= 1000
#[FlowField(method: 'count', relation: 'entries', where: ['amount' => ['>=', 1000]])]
protected function largeEntryCount(): Attribute { ... }

// WHERE amount != 0
#[FlowField(method: 'count', relation: 'entries', where: ['amount' => ['!=', 0]])]
protected function nonZeroEntryCount(): Attribute { ... }

// WHERE reference LIKE 'INV-%'
#[FlowField(method: 'count', relation: 'entries', where: ['reference' => ['like', 'INV-%']])]
protected function invoiceCount(): Attribute { ... }
```

Supported operators:

| Operator | Syntax | Arity / argument rule | SQL method |
|---|---|---|---|
| `>`, `<`, `>=`, `<=`, `!=`, `<>`, `like` | `['>=', 1000]` | Exactly 2 elements | `where($col, $op, $val)` |
| `between` | `['between', 100, 999]` | Exactly 3 elements | `whereBetween($col, [$min, $max])` |
| `not_between` | `['not_between', 100, 999]` | Exactly 3 elements | `whereNotBetween($col, [$min, $max])` |
| `not_in` | `['not_in', ['draft', 'void']]` | Exactly 2 elements; second element must be an array | `whereNotIn($col, $values)` |
| `not_null` | `['not_null']` | Exactly 1 element | `whereNotNull($col)` |
| `date` | `['date', '2026-01-15']` or `['date', '>=', '2026-01-15']` | 2 elements, or 3 elements where element 2 is one of `=`, `>`, `<`, `>=`, `<=`, `!=`, `<>` | `whereDate($col, ...)` |

Operator names are matched case-insensitively. When an exact lowercase operator name has the wrong element count or invalid arguments (for example, a non-array value for `not_in` or an unsupported comparison operator in a 3-element `date` clause), `FlowFieldDefinition` throws `InvalidArgumentException`. Uppercase or mixed-case operator names with wrong arity or invalid arguments (for example, `['NOT_IN', 'draft']` or `['BETWEEN', 10]`) fall back to `whereIn()` instead of throwing.

`ilike` is intentionally omitted because it is PostgreSQL-specific; `like` is already case-insensitive on SQLite and default MariaDB/MySQL collations. On PostgreSQL, place `->where('column', 'ilike', 'pattern')` directly inside the relationship method.

#### Between and Not Between

```php
// WHERE amount BETWEEN 100 AND 999
#[FlowField(method: 'count', relation: 'entries', where: ['amount' => ['between', 100, 999]])]
protected function midRangeCount(): Attribute { ... }

// WHERE amount NOT BETWEEN 100 AND 999
#[FlowField(method: 'count', relation: 'entries', where: ['amount' => ['not_between', 100, 999]])]
protected function outsideRangeCount(): Attribute { ... }
```

#### Not In

```php
// WHERE status NOT IN ('cancelled', 'draft')
#[FlowField(method: 'count', relation: 'orders', where: ['status' => ['not_in', ['cancelled', 'draft']]])]
protected function activeOrderCount(): Attribute { ... }
```

#### Date and Date Ranges

Use `date` for single-day or one-sided comparisons, and `between` / `not_between` for inclusive date or timestamp ranges:

```php
// Single day (2-arg form): WHERE DATE(posted_at) = '2026-01-15'
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', where: ['posted_at' => ['date', '2026-01-15']])]
protected function dailyTotal(): Attribute { ... }

// One-sided bound (3-arg form): WHERE DATE(posted_at) >= '2026-01-01'
#[FlowField(method: 'count', relation: 'entries', where: ['posted_at' => ['date', '>=', '2026-01-01']])]
protected function entriesSinceNewYear(): Attribute { ... }

// Inclusive date/timestamp range (index-friendly on B-tree indexes)
#[FlowField(
    method: 'sum',
    relation: 'entries',
    column: 'amount',
    where: ['posted_at' => ['between', '2026-01-01 00:00:00', '2026-12-31 23:59:59']],
)]
protected function year2026Total(): Attribute { ... }

// Excluded date range
#[FlowField(
    method: 'count',
    relation: 'entries',
    where: ['posted_at' => ['not_between', '2026-01-01 00:00:00', '2026-01-31 23:59:59']],
)]
protected function entriesOutsideJanuary(): Attribute { ... }
```

Because `where` is an associative array keyed by column name, one `#[FlowField]` attribute cannot hold two separate `date` clauses on the same column (such as `>=` and `<=` on `posted_at`). Use `between` with start/end timestamps instead (which also lets SQLite, MariaDB, and PostgreSQL use standard B-tree indexes rather than wrapping the column in `DATE()`), or apply both `whereDate()` calls inside the relationship method:

```php
public function januaryEntries()
{
    return $this->hasMany(LedgerEntry::class)
        ->whereDate('posted_at', '>=', '2026-01-01')
        ->whereDate('posted_at', '<=', '2026-01-31');
}
```

#### `whereNull` and `whereNotNull`

```php
// WHERE voided_at IS NULL
#[FlowField(method: 'count', relation: 'entries', where: ['voided_at' => null])]
protected function activeEntryCount(): Attribute { ... }

// WHERE voided_at IS NOT NULL
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', where: ['voided_at' => ['not_null']])]
protected function voidedTotal(): Attribute { ... }
```

#### Combining conditions

```php
#[FlowField(
    method: 'sum',
    relation: 'entries',
    column: 'amount',
    where: [
        'type'      => 'invoice',
        'amount'    => ['>', 0],
        'voided_at' => null,
    ]
)]
protected function activeInvoiceTotal(): Attribute { ... }
```

### Distinct Aggregates

Set `distinct: true` to apply `DISTINCT` on `count`, `sum`, `avg`, and `average`:

```php
// COUNT(DISTINCT movement_type)
#[FlowField(method: 'count', relation: 'stockMovements', column: 'movement_type', distinct: true)]
protected function distinctMovementTypeCount(): Attribute { ... }

// SUM(DISTINCT amount)
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', distinct: true)]
protected function distinctAmountSum(): Attribute { ... }

// AVG(DISTINCT amount) (also works with method: 'average')
#[FlowField(method: 'avg', relation: 'entries', column: 'amount', distinct: true)]
protected function distinctAmountAvg(): Attribute { ... }
```

For `sum`, `avg`, and `average`, `distinct: true` applies only when `column !== '*'`. For `count`, `distinct: true` is passed to `distinct()->count($column)` / `COUNT(DISTINCT $column)`.

### No-Cache Mode (`ttl: 0`)

Set `ttl: 0` to bypass cache reads and writes. The value is calculated directly from the database on every access:

```php
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', ttl: 0)]
protected function liveBalance(): Attribute { ... }

#[FlowField(method: 'sum', relation: 'entries', column: 'amount')]
protected function balance(): Attribute { ... }
```

```php
$customer->live_balance; // queries DB on every read
$customer->balance;      // served from cache, invalidated on write
```

`flowfield:warm` skips fields with `ttl: 0` when targeted explicitly via `--field`.

### Bulk Access (`getFlowFieldValues`)

Retrieve multiple FlowField values as an associative array using the same cache semantics as normal attribute access:

```php
// All FlowFields on the model
$values = $customer->getFlowFieldValues();
// ['balance' => 1250.75, 'entry_count' => 12, 'has_entries' => true, ...]

// Specific fields only
$values = $customer->getFlowFieldValues('balance', 'entry_count');
// ['balance' => 1250.75, 'entry_count' => 12]
```

```php
class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'   => $this->id,
            'name' => $this->name,
            ...$this->getFlowFieldValues('balance', 'entry_count', 'has_entries'),
        ];
    }
}
```

### API Resources

FlowFields are not appended to `toArray()` or `toJson()`, and the package ships no `JsonResource` subclass. Read FlowFields explicitly inside Laravel's `JsonResource` (via direct properties or `getFlowFieldValues()`), and preload them with `withFlowFields()` or `FlowFieldCache::warmBatch()` on collections to avoid N+1 queries.

#### Basic `JsonResource` Example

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

Use it directly for single-model responses. Because each field is read through `FlowFieldCache::remember()`, repeated requests hit L1/L2 cache instead of re-running aggregate SQL:

```php
public function show(Customer $customer): CustomerResource
{
    return new CustomerResource($customer);
}
```

#### Collections and Pagination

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

On Laravel 11+, `withFlowFields()` calls `FlowFieldCache::warmBatch()` via `Builder::afterQuery()`, running one grouped `GROUP BY` query per compatible `(relation, where)` signature and populating the in-request L1 cache so each `toArray()` reads without extra SQL or Redis round-trips. If you already hold a collection or paginator in memory, call `FlowFieldCache::warmBatch($customers, ['balance', 'entry_count'])` (or `$paginator->items()` on Laravel 10) before returning the resource collection.

Because `withFlowFields()` warms **L1** (in-request PHP array) and **L2** caches rather than populating `$model->attributes` or `$model->relations`, read fields inside `toArray()` either as direct properties or with `getFlowFieldValues()` (both route through `HasFlowFields::getAttribute()` and `FlowFieldCache::remember()`, hitting L1 with zero extra SQL when `ttl !== 0`):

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

#### Optional Request-Driven Fields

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

#### Serialization Notes

- **`DECIMAL` values**: PDO may return `sum`, `avg`, `min`, and `max` as numeric strings (for example, `'1250.75'`) and `0` when empty. Cast explicitly in `toArray()` when strict JSON numeric types are required (preserving `null` for `avg`, `average`, `min`, and `max`).
- **Boolean and count fields**: `count` returns `int`; `exists` and `doesnt_exist` return `bool`.
- **Empty results (`null`, `0`, `false`)**: cached via an internal miss sentinel, so repeated reads do not re-query the database.
- **Not stored in `$attributes` or `$relations`**: do not use `$this->attributes['balance']` or `$this->whenLoaded('balance')`. Read fields via `$this->balance` or `$this->getFlowFieldValues(...)`.
- **`ttl: 0` fields**: always query the database on every access, including after `withFlowFields()`. Avoid putting `ttl: 0` fields on large list endpoints.
- **Octane / long-running workers**: `ResetFlowFieldState` auto-registers when `laravel/octane` is installed to clear L1 cache, pending Laravel 10 `retrieved` fallbacks, and buffered batches per operation. On Swoole coroutine mode, set `FLOWFIELD_L1_CACHE=false`; reads then hit Redis L2 instead of SQL.

### Polymorphic Relations (`morphMany` / `morphOne`)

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

#### Polymorphic Child Invalidation (`morphFlowFieldTargets`)

Declare `$morphFlowFieldTargets` on the child model. Declaring an empty `$flowFieldTargets = []` is optional on morph-only models:

```php
class Comment extends Model
{
    use InvalidatesFlowFields;

    protected array $morphFlowFieldTargets = ['commentable'];
}
```

Each string entry resolves `{name}_type` and `{name}_id` automatically. Custom `Relation::morphMap()` aliases are resolved via `Relation::getMorphedModel()`, and resolved target classes are validated to be concrete Eloquent models using `HasFlowFields` before invalidation runs.

| Event | Behaviour |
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

### Relationship Support Matrix

| Relationship | `calculate` / `calculateMany` | `calculateBatch` (`withFlowFields` / `flowfield:warm`) | `ofMany` | `orderByFlowField` (`subquery` vs `join`) | `InvalidatesFlowFields` |
|---|---|---|---|---|---|
| `HasOne` | Yes (coalesced) | Grouped `GROUP BY` | Yes | `subquery` and `join` | `$flowFieldTargets` on child |
| `HasMany` | Yes (coalesced) | Grouped `GROUP BY` | Yes | `subquery` and `join` | `$flowFieldTargets` on child |
| `MorphOne` | Yes (coalesced) | Grouped `GROUP BY` (morph-scoped) | Yes | `subquery` and `join` | `$morphFlowFieldTargets` on child |
| `MorphMany` | Yes (coalesced) | Grouped `GROUP BY` (morph-scoped) | Yes | `subquery` and `join` | `$morphFlowFieldTargets` on child |
| `BelongsTo` | Yes (coalesced) | Per-model fallback | No (throws) | No (throws) | Manual (no back-reference FK on target) |
| `BelongsToMany` | Yes (coalesced) | Grouped `GROUP BY` (no `pivot_*` columns) | No (throws) | `subquery` only | Manual on `attach`/`detach`/`sync`/`toggle`, or custom `Pivot` |
| `HasManyThrough` | Yes (coalesced) | Grouped `GROUP BY` | No (throws) | `subquery` only | Multi-hop via intermediate model |
| `HasOneThrough` | Yes (coalesced) | Grouped `GROUP BY` | No (throws) | `subquery` only | Multi-hop via intermediate model |
| `MorphTo` | Yes (coalesced) | Per-model fallback | No (throws) | No (throws) | Manual (no back-reference FK on target) |
| `MorphToMany` | Yes (coalesced) | Grouped `GROUP BY` (morph-scoped, no `pivot_*` columns) | No (throws) | `subquery` only | Manual on `attach`/`detach`/`sync`/`toggle`, or custom `MorphPivot` |
| `MorphedByMany` | Yes (coalesced) | Grouped `GROUP BY` (morph-scoped, no `pivot_*` columns) | No (throws) | `subquery` only | Manual on `attach`/`detach`/`sync`/`toggle`, or custom `MorphPivot` |

Notes on the matrix:

- `ofMany` requires `method: 'lookup'` and throws `InvalidArgumentException` for any relation other than `HasOneOrMany` or `MorphOneOrMany`.
- `orderByFlowField()` uses the `'join'` strategy only for `HasOneOrMany` and `MorphOneOrMany` aggregate methods (`sum`, `count`, `avg`, `average`, `min`, `max`, `exists`, `doesnt_exist`) without `ofMany`. `lookup`, `ofMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` always use `'subquery'`. `BelongsTo` and `MorphTo` throw `InvalidArgumentException`.
- `MorphedByMany` extends `MorphToMany`, so `calculateBatch()` applies its pivot morph-type constraint automatically even under `Relation::noConstraints()`.
- `calculateMany()` and `calculateBatch()` use `->toBase()->select([])->selectRaw(...)` so `BelongsToMany`, `MorphToMany`, and `MorphedByMany` queries do not leak `pivot_*` columns under strict SQL `GROUP BY`.
- Global scopes (`SoftDeletes` and custom `addGlobalScope()` definitions) and explicit removals (`withTrashed()`, `onlyTrashed()`, `withoutGlobalScope()`) are preserved across `calculate()`, `calculateMany()`, `calculateBatch()`, `ofMany`, and `orderByFlowField()`.
- Bare `morphOne` and `hasOneThrough` relations without `ofMany()`, `latestOfMany()`, or a narrowing `where()` follow Eloquent SQL semantics (no implicit `LIMIT 1` in aggregate `GROUP BY` queries).
- Laravel 11.21+ `->chaperone()` relations are compatible without changes: `chaperone()` only attaches an `afterQuery()` hydration hook and does not modify SQL, `wheres`, or `removedScopes()`. `InvalidatesFlowFields` still requires `$flowFieldTargets` or `$morphFlowFieldTargets` on the child model.

#### Why Dot-Notation Relationships Are Not Supported

`#[FlowField(relation: 'orders.lines')]` is intentionally not supported. Every calculation, batching, sorting, and column-diff path expects `relation` to resolve to a single Eloquent `Relation` method (`$parent->{$definition->relation}()`):

- **Join complexity and fan-out risk**: multi-hop `JOIN` chains across mixed cardinalities (`HasMany -> BelongsTo`, `BelongsToMany -> HasMany`) can multiply rows and inflate `SUM` / `COUNT` totals unless constrained carefully.
- **Intermediate scopes and polymorphism**: every hop would need to preserve global scopes (`SoftDeletes` included), `removedScopes()`, custom relation `where()` clauses, `morphType` filters, and unique aliases for self-referencing chains. `MorphTo` hops cannot be joined to a single SQL table.
- **Column ambiguity and invalidation tracking**: unqualified `column` and `where` keys must be qualified against the leaf alias, and `InvalidatesFlowFields::getAffectedFields()` compares changes from the direct source model rather than intermediate tables.

Use these alternatives instead:

- **2 hops (one intermediate model)**: define a standard `hasManyThrough()` or `hasOneThrough()` relationship, which works across `calculate()`, `calculateMany()`, `calculateBatch()`, `orderByFlowField()`, and `SoftDeletes`.
- **3+ hops**: maintain FlowFields at the intermediate level with multi-hop `InvalidatesFlowFields` (default `max_invalidation_depth: 5`), or return a single `Relation` object from a deep-relationship package.

### Automatic Invalidation (`InvalidatesFlowFields`)

`InvalidatesFlowFields` hooks Eloquent `created`, `updated`, `deleted`, and (when present) `restored` events, deferring cache invalidation and optional `auto_warm` via `DB::afterCommit()`. If a database transaction rolls back, cached values are neither wiped nor overwritten with uncommitted data.

When a parent model also uses `InvalidatesFlowFields`, invalidations propagate recursively up the parent chain (for example, `OrderLine -> Order -> Customer`) up to `flowfield.max_invalidation_depth` (default `5`) with cycle protection.

```php
class OrderLine extends Model
{
    use InvalidatesFlowFields;

    // Map: ParentModel::class => 'foreign_key_on_this_table'
    protected array $flowFieldTargets = [
        Order::class    => 'order_id',
        Customer::class => 'customer_id',
    ];
}
```

### Batch Deferral and Mass Query Invalidations (`FlowFieldBatch`)

Because `Model::insert()`, `where()->update()`, `where()->delete()`, and raw SQL bypass Eloquent model events, use `FlowFieldBatch::defer()` or `FlowFieldCache::invalidateMany()` when bulk-writing:

```php
use Illuminate\Support\Facades\DB;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;

// Deduplicate event-driven invalidations during bulk Eloquent writes
FlowFieldBatch::defer(function (): void {
    foreach ($rows as $row) {
        OrderLine::create($row);
    }
});

// Manually invalidate after mass query builder or raw SQL updates
FlowFieldBatch::defer(function () use ($customerIds): void {
    DB::table('ledger_entries')
        ->whereIn('customer_id', $customerIds)
        ->update(['type' => 'archived']);

    FlowFieldCache::invalidateMany(Customer::class, $customerIds);
});
```

- **Column-scoped selective invalidation and warming**: updates that touch only columns absent from the target model's FlowField definitions (including `where` keys, non-`*` aggregated columns, `distinct` columns, and `ofMany` ordering columns) skip invalidation. Table-qualified column names (e.g. `entries.amount`) are normalized before comparison. When relevant columns change on a non-pointer update, only the affected fields are invalidated (and re-warmed when `auto_warm` is enabled). When `auto_warm` is off, multi-hop propagation selects only primary key and foreign/morph pointer columns instead of `SELECT *`.
- **Foreign key reassignment**: moving a child record to another parent invalidates both the old and new parent after commit.

### Pivot Invalidation

Eloquent's `attach()`, `detach()`, `sync()`, and `toggle()` write directly to the pivot table and bypass model events (`created`, `updated`, `deleted`), so `InvalidatesFlowFields` does not fire automatically for those calls.

Wrap pivot mutations in `FlowFieldBatch::defer()` with `FlowFieldBatch::record()` to deduplicate invalidations and run them after commit, or call `FlowFieldCache::invalidateMany()` directly after the pivot operation:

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

As an alternative for single-record pivot operations, attach a custom `Pivot` or `MorphPivot` model with `->using(...)` and add `InvalidatesFlowFields` to that pivot model. Direct model saves and deletes on the pivot class trigger invalidation automatically, while bulk `attach()`, `detach()`, `sync()`, and `toggle()` calls still require explicit invalidation.

### Manual Operations

#### Force-recalculate (`calcFlowFields`)

Computes and stores FlowField values immediately:

```php
$customer->calcFlowFields('balance', 'entry_count');
$customer->calcFlowFields();
```

#### Flush cache (`flushFlowFields`)

Invalidates cached values for one or all fields on a record (respecting tags when `tag_based` is enabled):

```php
$customer->flushFlowFields('balance');
$customer->flushFlowFields();
```

#### Inspect definitions (`getFlowFieldDefinitions`)

Callable statically or on a model instance:

```php
$definitions = Customer::getFlowFieldDefinitions();
// ['balance' => FlowFieldDefinition, 'entry_count' => FlowFieldDefinition, ...]

$definitions['balance']->name;     // 'balance'
$definitions['balance']->method;   // 'sum'
$definitions['balance']->relation; // 'ledgerEntries'
$definitions['balance']->column;   // 'amount'
$definitions['balance']->where;    // []
$definitions['balance']->ofMany;   // null (or 'latest', 'max', etc.)
$definitions['balance']->distinct; // false
$definitions['balance']->ttl;      // null (uses global config)
$definitions['balance']->cacheKey; // null
```

#### Direct cache helper (`FlowFieldCache`)

`FlowFieldCache` exposes static helpers including `get()`, `put()`, `remember()`, `invalidate()`, `invalidateAll()`, `warm()`, `flush()`, `buildKey()`, `buildKeyFromParts()`, `buildTag()`, `usesFlowFields()`, and `resetMemoizedState()`.

- `FlowFieldCache::flush()` only flushes the FlowField root tag on tag-capable stores when `tag_based` is `true`. On untagged stores it throws `LogicException` rather than wiping the application's shared cache store.
- `FlowFieldCache::resetMemoizedState()` clears memoized table-name and tag-support caches for long-running processes (such as Octane) or runtime config switches in tests.

### Eager Computation (`withFlowFields`)

FlowFields are not appended to `toArray()` or `toJson()`. Use `withFlowFields()` to precompute values for a query result:

```php
$customers = Customer::withFlowFields('balance', 'entry_count')->get();
$customers = Customer::withFlowFields()->get();

foreach ($customers as $customer) {
    echo $customer->balance;     // cache hit (unless ttl is 0)
    echo $customer->entry_count; // cache hit (unless ttl is 0)
}
```

On Laravel 11+, `withFlowFields()` uses `Builder::afterQuery()` and delegates to `FlowFieldCache::warmBatch()`, which collapses compatible `HasOneOrMany`, `MorphOneOrMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` aggregates sharing the same `(relation, where)` into grouped `WHERE key IN (...) GROUP BY key` queries (falling back to `FlowFieldCalculator::calculateMany()` for `lookup`, `ofMany`, `BelongsTo`, and `MorphTo`). On Laravel 10 (where `afterQuery()` does not exist), it falls back to a single guarded `retrieved` listener registered once per dispatcher and model class. Fields configured with `ttl: 0` still query the database on every read.

### Sorting by FlowField (`orderByFlowField`)

Sort query results with a correlated subquery:

```php
$customers = Customer::orderByFlowField('balance', 'desc')->get();

$customers = Customer::where('active', true)
    ->orderByFlowField('entry_count', 'desc')
    ->paginate(25);
```

- Supports `HasOneOrMany` (including `MorphOneOrMany` and self-referencing relations), `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` (via Eloquent's `getRelationExistenceQuery()`).
- Supports `sum`, `count`, `avg`, `average`, `min`, `max`, `exists`, `doesnt_exist` (with 0-row parents sorting as `1`), `distinct: true` on `count`/`sum`/`avg`/`average`, and `lookup` / `ofMany`.
- Supports `order_by_strategy` (`'subquery'` default, or opt-in `'join'` using a derived-table `LEFT JOIN ... GROUP BY` for `HasOneOrMany` / `MorphOneOrMany` aggregates). On SQLite with covering indexes, `'subquery'` performed slightly faster than `'join'` in the 20M-row benchmark; on the 2.27M-row PostgreSQL run, `'join'` was `11.1x` faster on `sum` and `15.6x` faster on `doesnt_exist`.
- Supports `lookup` (and `ofMany`) via a correlated `LIMIT 1` / `ORDER BY ... LIMIT 1` subquery. Add a composite index on `(foreign_key, order_column, primary_key)` for large tables.
- Preserves base constraints from the relationship query and applies the FlowField's `where` conditions.
- Constrains morph type automatically for `morphMany`, `morphOne`, `morphToMany`, and `morphedByMany` relations.
- Aliases the subquery table automatically for self-referencing relations.
- Validates column identifiers and wraps non-`*` names with the query grammar.
- Throws `InvalidArgumentException` for wildcard `lookup` columns, unsupported methods, invalid identifiers, or unsupported relations (`BelongsTo` and `MorphTo`).

## Configuration

All settings live in `config/flowfield.php`.

```php
return [
    'cache' => [
        'store'  => env('FLOWFIELD_CACHE_STORE'),
        'prefix' => 'flowfield',
        'ttl'    => null,
    ],

    'auto_warm' => false,
    'tag_based' => true,
    'fail_open' => env('FLOWFIELD_FAIL_OPEN', false),
    'max_invalidation_depth' => 5,
    'l1_cache' => env('FLOWFIELD_L1_CACHE', true),
    'l1_max_entries' => 500,
    'order_by_strategy' => env('FLOWFIELD_ORDER_BY_STRATEGY', 'subquery'),
];
```

- **`cache.store`**: Cache store name (`null` uses Laravel's default store).
- **`cache.prefix`**: Prefix prepended to all FlowField cache keys and tags.
- **`cache.ttl`**: Default TTL in seconds (`null` stores forever until invalidated). Individual fields can override via `ttl`, and `ttl: 0` disables caching for that field.
- **`auto_warm`**: When `true`, re-warms all FlowFields on the invalidated parent model after transaction commit.
- **`tag_based`**: Uses cache tags (root tag + per-entity tag) when the configured store implements `TaggableStore` and reports tag support. Automatically falls back to key-by-key invalidation when unsupported or if resolving the store throws.
- **`fail_open`**: When `true`, cache driver exceptions during `get`, `put`, `remember`, `invalidate`, `invalidateAll`, or `flush` are logged via `Log::warning()` and reads fall back to live SQL queries. Pair this with a finite `cache.ttl` so any missed invalidation during an outage expires automatically once the store recovers. `LogicException` from calling `FlowFieldCache::flush()` on an untagged store is never suppressed.
- **`max_invalidation_depth`**: Maximum parent hops followed during multi-hop invalidation (default `5`; set `0` to disable propagation past the direct parent).
- **`l1_cache`**: Enables a bounded in-request PHP array cache so repeated reads of the same field avoid hitting the backing cache store. Automatically evicted on `invalidate`, `invalidateAll`, `flush`, and `FlowFieldCache::resetMemoizedState()`.
- **`l1_max_entries`**: Maximum number of entries held in the L1 in-request cache (default `500`; oldest entry is evicted when full).
- **`order_by_strategy`**: Query strategy for `orderByFlowField()` on `HasOneOrMany` / `MorphOneOrMany` aggregates (`'subquery'` default; `'join'` enables a derived-table `LEFT JOIN ... GROUP BY`; `lookup`, `ofMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, and `Through` relations always use `'subquery'`).

### Recommended Performance Configuration

The defaults in `config/flowfield.php` favor safety on unknown stacks. For production workloads, adjust these settings based on your cache store, database engine, and runtime (numbers below come from the local `2,268,820`-row `medium` benchmark in `benchmarks/results-{sqlite,mariadb,pgsql}.json`):

| Setting | Recommended Value | Measured Evidence & Rationale |
|---|---|---|
| `cache.store` | `'redis'` or `'memcached'` | Warm L2 Redis reads (`76.96 ms` to `85.06 ms`) ran roughly `2.3x` to `2.5x` faster than `file` cache (`191.08 ms` to `198.66 ms`). `flowfield:warm` (500 items) ran roughly `2.8x` to `4.0x` faster on Redis (`1,798.94 ms` to `2,534.49 ms`) than on `file` (`7,124.14 ms` to `7,433.13 ms`), and `flowfield:flush` (500 items) ran `6.8x` to `8.1x` faster. Never use `'array'` on Octane. |
| `l1_cache` | `true` (FPM, FrankenPHP, RoadRunner, Swoole non-coroutine) / `false` (Swoole coroutine) | Repeated in-request reads hit L1 in `6.61 ms` to `7.96 ms` vs `76.96 ms` to `85.06 ms` on Redis L2 (roughly `11x` to `12x` faster). Turn `l1_cache` off in Swoole coroutine mode because concurrent coroutines share PHP process memory. |
| `tag_based` | `true` (Redis / Memcached) | Enables tagged single-field forgets, entity-tag `invalidateAll()`, and root-tag `FlowFieldCache::flush()` without touching unrelated app keys. Single-field `invalidate()` already works on untagged stores via `forget()`, and untagged stores fall back to key-by-key invalidation automatically. |
| `order_by_strategy` | `'join'` (PostgreSQL) / `'subquery'` default (SQLite, MariaDB) | On PostgreSQL `18.6` (`2.27M` rows), `'join'` beat `'subquery'` by `11.1x` on `sum` (`273.26 ms` vs `3,029.10 ms`), `15.6x` on `doesnt_exist` (`205.49 ms` vs `3,203.92 ms`), and `1.13x` on `distinct_sum` (`3,107.09 ms` vs `3,511.11 ms`). On SQLite `3.54.1` and MariaDB `12.3.4`, `'join'` beat `'subquery'` on `sum` (`90.99 ms` vs `161.16 ms`; `409.51 ms` vs `686.26 ms`) while `'subquery'` was faster on `doesnt_exist` and `distinct_sum`. |
| `auto_warm` | `false` default; `true` only for read-heavy hot parents | Re-warming on every commit adds SQL work to write paths. When you enable `auto_warm` or run bulk updates, wrap writes in `FlowFieldBatch::defer()` (on Redis, mass writes dropped from `785.73 ms` to `583.70 ms` on SQLite (-25.7%), `836.22 ms` to `581.42 ms` on MariaDB (-30.5%), and `953.05 ms` to `707.60 ms` on PostgreSQL (-25.8%), cutting tag flushes from `500` to `3`). |
| `fail_open` | `false` default; `true` only with finite `cache.ttl` | Keeps reads serving live SQL during a cache outage. Pair with a finite `cache.ttl` so missed invalidations expire automatically once the store recovers. |
| `max_invalidation_depth` | `0` if single-hop only; `5` default for multi-hop trees | Setting `0` skips loading grandparent models when you do not declare multi-hop FlowFields. |

Recommended production `.env` baseline (standard PHP-FPM, FrankenPHP, RoadRunner, or Swoole non-coroutine with Redis):

```dotenv
FLOWFIELD_CACHE_STORE=redis
FLOWFIELD_L1_CACHE=true
FLOWFIELD_FAIL_OPEN=false
# Switch to 'join' on PostgreSQL when sorting by HasOneOrMany/MorphOneOrMany aggregates
FLOWFIELD_ORDER_BY_STRATEGY=subquery
```

Three query-level practices pair with this configuration:

1. Use `withFlowFields()` (or `FlowFieldCache::warmBatch()`) on list endpoints instead of per-model reads. Across 100 customers with `BelongsToMany`, `HasManyThrough`, and `HasOneThrough` fields on `2.27M` rows, grouped batching ran `3` queries (`28.41 ms` on SQLite, `42.97 ms` on MariaDB, `178.63 ms` on PostgreSQL) with zero `pivot_*` columns selected.
2. Avoid `ttl: 0` on list or API Resource endpoints because every read bypasses both L1 and L2 caches and runs live SQL.
3. Add a composite index on `(foreign_key, order_column, primary_key)` for tables queried with `orderByFlowField()` on `lookup` or `ofMany` fields (`11.15 ms` on SQLite, `486.80 ms` on MariaDB, and `278.21 ms` on PostgreSQL at `2.27M` rows).

### Laravel Octane (FrankenPHP, Swoole, RoadRunner)

When `laravel/octane` is installed, `FlowFieldServiceProvider` automatically registers `Schtzie\FlowField\Listeners\ResetFlowFieldState` on these lifecycle events:

- `Laravel\Octane\Events\RequestReceived`
- `Laravel\Octane\Events\TaskReceived`
- `Laravel\Octane\Events\TickReceived`
- `Laravel\Octane\Events\OperationTerminated`

On each event, `ResetFlowFieldState` calls `FlowFieldCache::flushL1()`, `FlowFieldCache::clearPendingRetrievedFallbacks()`, and `FlowFieldBatch::reset()`. Immutable trait detection and attribute registries stay warm across requests so workers avoid repeated reflection.

If you register listeners explicitly in `config/octane.php`, reference the class name (never a Closure) so `php artisan config:cache` continues to work:

```php
use Laravel\Octane\Events\OperationTerminated;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;
use Schtzie\FlowField\Listeners\ResetFlowFieldState;

return [
    'listeners' => [
        RequestReceived::class => [
            // ...default Octane listeners
            ResetFlowFieldState::class,
        ],
        TaskReceived::class => [
            // ...default Octane listeners
            ResetFlowFieldState::class,
        ],
        TickReceived::class => [
            // ...default Octane listeners
            ResetFlowFieldState::class,
        ],
        OperationTerminated::class => [
            // ...default Octane listeners
            ResetFlowFieldState::class,
        ],
    ],
];
```

Runtime guidance:

- **Shared L2 cache required**: configure Redis or Memcached for `flowfield.cache.store`. Do not use `array` on Octane because each worker owns an isolated memory array.
- **Dynamic multi-tenant connections or runtime config switches**: call `FlowFieldCache::resetMemoizedState()` in your tenant-switching middleware so `$modelMetaCache` and `$usesTagsCache` are cleared alongside L1 values.
- **Swoole coroutine mode**: concurrent coroutines inside one worker share PHP static arrays (`$l1Cache` and `FlowFieldBatch`). Set `FLOWFIELD_L1_CACHE=false` and avoid `FlowFieldBatch::defer()` across coroutine yields.
- **FrankenPHP worker mode, RoadRunner, and Swoole non-coroutine (`SWOOLE_PROCESS`)**: safe with automatic `ResetFlowFieldState` registration and a shared L2 cache store.

## Artisan Commands

Both commands discover concrete `App\Models\*` classes using `HasFlowFields` under `app_path('Models')` and iterate records via `chunkById(200)`. Models outside `app/Models` must be passed explicitly.

### Warm Cache

```bash
# Warm all discovered models in app/Models
php artisan flowfield:warm

# Warm a specific model
php artisan flowfield:warm "App\Models\Customer"

# Warm a specific record (supports --id=0; requires model)
php artisan flowfield:warm "App\Models\Customer" --id=42

# Warm a specific field (validated against definitions; skips ttl: 0)
php artisan flowfield:warm "App\Models\Customer" --field=balance
```

### Flush Cache

```bash
# Invalidate FlowField entries for all discovered models in app/Models
php artisan flowfield:flush

# Invalidate FlowField entries for a specific model (selects key column only)
php artisan flowfield:flush "App\Models\Customer"

# Invalidate FlowField entries for a specific record (supports --id=0; requires model)
php artisan flowfield:flush "App\Models\Customer" --id=42
```

`flowfield:flush` does not call `FlowFieldCache::flush()`; it calls `FlowFieldCache::invalidateAll()` per record for discovered or targeted models.

## How Cache Keys Work

FlowField cache keys include the connection name and percent-encode `:` inside segments to prevent collisions across connections, IDs, or custom keys:

```text
{prefix}:{connection}:{table}:{id}:{field_name}

Examples:
  flowfield:mysql:customers:42:balance
  flowfield:mysql:customers:42:entry_count
  flowfield:mysql:posts:7:comment_count
```

The `cacheKey` parameter overrides `{field_name}`:

```php
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', cacheKey: 'bal')]
protected function balance(): Attribute { ... }
// Key: flowfield:mysql:customers:42:bal
```

When `tag_based` is enabled on a taggable store, writes attach two tags: the root tag `{prefix}:all` and the entity tag `{prefix}:{connection}:{table}:{id}`.

## Real-World Use Cases

### ERP: Customer Ledger

```php
class Customer extends Model
{
    use HasFlowFields;

    public function ledgerEntries() { return $this->hasMany(LedgerEntry::class); }

    #[FlowField(method: 'sum', relation: 'ledgerEntries', column: 'amount')]
    protected function balance(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'ledgerEntries', column: 'amount',
        where: ['amount' => ['>', 0]])]
    protected function totalInvoiced(): Attribute { ... }

    #[FlowField(method: 'count', relation: 'ledgerEntries', where: ['voided_at' => null])]
    protected function activeEntryCount(): Attribute { ... }

    #[FlowField(method: 'lookup', relation: 'ledgerEntries', column: 'type', ofMany: 'latest')]
    protected function lastTransactionType(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'ledgerEntries', column: 'amount', ttl: 0)]
    protected function liveBalance(): Attribute { ... }
}
```

### Inventory: Item Ledger Entry

```php
class Item extends Model
{
    use HasFlowFields;

    public function stockMovements() { return $this->hasMany(StockMovement::class); }

    #[FlowField(method: 'sum', relation: 'stockMovements', column: 'quantity')]
    protected function inventoryQuantity(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'stockMovements', column: 'quantity',
        where: ['movement_type' => 'purchase'])]
    protected function totalReceived(): Attribute { ... }

    #[FlowField(method: 'count', relation: 'stockMovements', column: 'movement_type', distinct: true)]
    protected function distinctMovementTypeCount(): Attribute { ... }

    #[FlowField(method: 'count', relation: 'stockMovements',
        where: ['quantity' => ['between', 1, 100]])]
    protected function smallBatchMovementCount(): Attribute { ... }
}
```

### SaaS: Tenant Metrics

```php
class Tenant extends Model
{
    use HasFlowFields;

    public function users()    { return $this->hasMany(User::class); }
    public function invoices() { return $this->hasMany(Invoice::class); }

    #[FlowField(method: 'count', relation: 'users')]
    protected function userCount(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'invoices', column: 'amount',
        where: ['status' => 'paid'])]
    protected function totalRevenue(): Attribute { ... }

    #[FlowField(method: 'exists', relation: 'invoices', where: ['status' => 'overdue'])]
    protected function hasOverdueInvoices(): Attribute { ... }

    #[FlowField(method: 'lookup', relation: 'invoices', column: 'status', ofMany: 'latest')]
    protected function latestInvoiceStatus(): Attribute { ... }
}
```

### Content Platform: Polymorphic Comments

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

    #[FlowField(method: 'avg', relation: 'comments', column: 'rating')]
    protected function averageRating(): Attribute { ... }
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

class Comment extends Model
{
    use InvalidatesFlowFields;

    protected array $morphFlowFieldTargets = ['commentable'];

    public function commentable()
    {
        return $this->morphTo();
    }
}

$post->comment_count;  // 12
$video->comment_count; // 3 (isolated per morph type)

$comment->update(['commentable_type' => Video::class, 'commentable_id' => $video->id]);
// Invalidates both Post and Video after commit
```

## Limitations

- **Eventual consistency**: there is a brief window between a database commit and cache invalidation.
- **Fail-open cache fallback is opt-in**: by default (`fail_open: false`), cache driver exceptions propagate. Enable `fail_open: true` with a finite `cache.ttl` to fall back to live SQL queries during cache outages while bounding staleness after recovery.
- **Mass query and pivot operations bypass Eloquent events**: `Model::insert()`, `where()->update()`, `where()->delete()`, raw SQL queries, and pivot methods (`attach()`, `detach()`, `sync()`, `toggle()`) do not trigger `InvalidatesFlowFields` automatically. Call `FlowFieldCache::invalidateMany()`, `FlowFieldBatch::defer()` with `FlowFieldBatch::record()`, a finite TTL, or `flowfield:flush` / `flowfield:warm` when bulk-writing outside model events. See [Pivot Invalidation](#pivot-invalidation) for an example.
- **In-memory cache recommended**: Redis or Memcached are suited for FlowField reads; the built-in L1 in-request cache (`l1_cache: true`) reduces repeated lookups inside one request, but file or database stores still add I/O overhead on cold reads.
- **Bounded multi-hop invalidation**: multi-hop propagation follows parent models that also use `InvalidatesFlowFields` up to `max_invalidation_depth` (default `5`), loading each intermediate parent record.
- **No cross-database relations**: FlowFields rely on standard Eloquent relationships on a single connection.
- **No dot-notation nested relations**: `relation` must name a single Eloquent relationship method (use `hasManyThrough` / `hasOneThrough` for 2 hops). See [Why Dot-Notation Relationships Are Not Supported](#why-dot-notation-relationships-are-not-supported).
- **`lookup` ordering index requirement**: `orderByFlowField()` on `lookup` / `ofMany` fields runs a correlated `ORDER BY ... LIMIT 1` subquery per parent row; add a composite index covering `(foreign_key, order_column, primary_key)` on large tables.
- **Long-running workers (Octane)**: `ResetFlowFieldState` auto-registers when Octane is installed to clear L1 cache, buffered batches, and pending Laravel 10 `retrieved` fallbacks per operation. On Swoole coroutine mode, set `FLOWFIELD_L1_CACHE=false` and avoid `FlowFieldBatch::defer()` across coroutine yields; on multi-tenant apps switching default connections at runtime, call `FlowFieldCache::resetMemoizedState()`.

## Based on

This project is a fork of [openplain/laravel-flowfield](https://github.com/openplain/laravel-flowfield), originally created by [Openplain](https://openplain.dev) under the MIT License, with modifications and enhancements maintained by [schtzie](https://github.com/schtzie).

## Inspiration

References for the Dynamics NAV / Business Central FlowField concept:

- [FlowFields overview](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/developer/devenv-flowfields)
- [SIFT technology](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/developer/devenv-sift-technology)
- [SIFT and SQL Server](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/developer/devenv-sift-and-sql-server)
- [Migrating from SIFT to NCCI](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/developer/devenv-migrating-from-sift-to-ncci)

## Benchmarks

A repeatable benchmark harness lives in `benchmarks/` and supports **SQLite**, **MariaDB**, and **PostgreSQL** databases alongside **array**, **file**, and **Redis** (`phpredis`) cache stores. Run it with:

```bash
php benchmarks/run.php --driver=sqlite --scale=20m
php benchmarks/run.php --driver=mariadb --scale=medium
php benchmarks/run.php --driver=pgsql --scale=medium
```

Available flags include `--scale=small|medium|20m`, `--host`, `--port`, `--database`, `--username`, `--password`, `--keep-db`, `--redis-host`, `--redis-port`, `--redis-db` (defaults to DB `15` to stay isolated from DB `0`), `--redis-password`, `--no-redis`, and `--help`. When Redis is reachable, the runner verifies tagged single-field invalidation, root-tag flush isolation, batched writes, and Artisan commands against the live Redis server, then clears DB `15` on exit.

### SQLite (20M Rows)

The primary scale run exercises a 20,046,720-row SQLite file-backed dataset (`10M` ledger lines, `5M` stock movements, `3M` polymorphic comments, `1.8M` tasks; `2.16 GB` indexed) with PHP `8.4.28`, Laravel `13.49.0`, SQLite `3.54.1`, and OPcache CLI disabled. See [benchmarks/PERFORMANCE_REPORT.md](benchmarks/PERFORMANCE_REPORT.md) for the full report and `EXPLAIN QUERY PLAN` output.

Key measured query reductions from batching, multi-aggregate coalescing, and selective warming:

| Scenario | Before Queries | After Queries | Change |
|---|---:|---:|---:|
| `flowfield:warm` (1,000 items, 3 fields, 5M movements) | 3,007 | 17 | -99.4% |
| `scopeWithFlowFields()` (100 customers, 5 fields incl. 1 `lookup`) | 501 | 102 | -79.6% |
| `auto_warm: true` (7 write operations) | 459 | 331 | -27.9% |

Additional measured takeaways on 20M rows:

- **L1 vs L2 `file` cache (100 customers x 2 fields)**: warm L1 took `6.75 ms` (`p95=0.11 ms`) vs `250.06 ms` (`p95=4.50 ms`) on warm L2 `file` and `1058.55 ms` on cold `file`.
- **Composite-indexed `orderByFlowField()` (`lookup` + `ofMany`)**: scanning 5,000 customers over 10M lines took `15.74 ms` (`13.89 ms` SQL) once indexed and warm.
- **Peak PHP memory**: `24 MB` during seeding and `40 MB` peak across the entire run (`128M` memory limit).

### SQLite, MariaDB, PostgreSQL, and Redis (2.27M Rows)

Cross-database verification runs against **SQLite `3.54.1`**, **MariaDB `12.3.4`**, **PostgreSQL `18.6`**, and **Redis `7.4.12`** (`phpredis 6.3.0`) on the `medium` dataset (`2,268,820` rows, `65 / 65` functional assertions passing on all three database engines). See [benchmarks/PERFORMANCE_REPORT-sqlite.md](benchmarks/PERFORMANCE_REPORT-sqlite.md), [benchmarks/PERFORMANCE_REPORT-mariadb.md](benchmarks/PERFORMANCE_REPORT-mariadb.md), and [benchmarks/PERFORMANCE_REPORT-pgsql.md](benchmarks/PERFORMANCE_REPORT-pgsql.md) for full tables and `EXPLAIN` output.

| Scenario | SQLite `3.54.1` | MariaDB `12.3.4` | PostgreSQL `18.6` |
|---|---:|---:|---:|
| Total benchmark run (`65 / 65` assertions, peak RAM) | `53.09 s` (`40.50 MB`) | `69.08 s` (`40.50 MB`) | `205.40 s` (`42.50 MB`) |
| Warm L1 over Redis (`100 x 2` reads) | `6.74 ms` (`p50=0.053 ms`) | `7.96 ms` (`p50=0.061 ms`) | `6.61 ms` (`p50=0.052 ms`) |
| Warm L2 Redis tagged (`100 x 2` reads) | `83.11 ms` (`p50=0.812 ms`) | `85.06 ms` (`p50=0.819 ms`) | `76.96 ms` (`p50=0.753 ms`) |
| Warm L2 `file` untagged (`100 x 2` reads) | `198.66 ms` (`p50=1.871 ms`) | `194.76 ms` (`p50=1.840 ms`) | `191.08 ms` (`p50=1.781 ms`) |
| Cold all methods (`29` queries) | `28.12 ms` (`10.16 ms` SQL) | `229.00 ms` (`192.36 ms` SQL) | `71.89 ms` (`53.14 ms` SQL) |
| `withFlowFields()` N=100 (`102` queries) | `180.62 ms` (`33.30 ms` SQL) | `262.20 ms` (`123.17 ms` SQL) | `355.97 ms` (`215.76 ms` SQL) |
| Extended `calculateBatch()` (100 customers, BTM/HMT/HOT) | `28.41 ms` (`3` queries, `0` `pivot_`) | `42.97 ms` (`3` queries, `0` `pivot_`) | `178.63 ms` (`3` queries, `0` `pivot_`) |
| `orderByFlowField()` `sum` (`subquery` vs `join`) | `161.16 ms` vs `90.99 ms` | `686.26 ms` vs `409.51 ms` | `3,029.10 ms` vs `273.26 ms` |
| `orderByFlowField()` `doesnt_exist` (`subquery` vs `join`) | `44.14 ms` vs `76.76 ms` | `383.11 ms` vs `518.22 ms` | `3,203.92 ms` vs `205.49 ms` |
| `orderByFlowField()` `distinct_sum` (`subquery` vs `join`) | `80.27 ms` vs `147.50 ms` | `513.05 ms` vs `534.44 ms` | `3,511.11 ms` vs `3,107.09 ms` |
| `orderByFlowField()` `lookup` + `ofMany` (`latest`) | `11.15 ms` | `486.80 ms` | `278.21 ms` |
| Redis mass writes, unbatched (100 rows) | `785.73 ms` (`500` tag flushes) | `836.22 ms` (`500` tag flushes) | `953.05 ms` (`500` tag flushes) |
| Redis mass writes, `FlowFieldBatch::defer()` | `583.70 ms` (`3` tag flushes) | `581.42 ms` (`3` tag flushes) | `707.60 ms` (`3` tag flushes) |
| `flowfield:warm` (500 items, Redis vs `file`) | `1,798.94 ms` vs `7,240.22 ms` | `2,463.32 ms` vs `7,433.13 ms` | `2,534.49 ms` vs `7,124.14 ms` |
| `flowfield:flush` (500 items, Redis vs `file`) | `453.75 ms` vs `3,136.68 ms` | `381.21 ms` vs `3,089.01 ms` | `441.74 ms` vs `2,990.57 ms` |

Running strict-mode MariaDB and PostgreSQL checks also verified and guarded `FlowFieldCalculator::calculateMany()` against `BelongsToMany` pivot-column leakage in multi-aggregate `SELECT` queries, and confirmed on live Redis that single-field `flushFlowFields()` leaves sibling fields intact while `FlowFieldCache::flush()` preserves unrelated application keys. Note that single-run numbers reflect local container I/O variance at capture time.

## Testing and Code Style

```bash
composer test
composer lint:check
```

Verified locally on PHP `8.4.28` / PHPUnit `12.5.51`:

- **Unit and feature suite**: `294 tests, 1,072 assertions` passing, covering all aggregate methods (`sum`, `count`, `avg`, `average`, `min`, `max`, `exists`, `doesnt_exist`, `lookup`/`ofMany`, and `distinct: true`), all `where` operators (including `not_in`, `not_between`, and `date`), all 11 Eloquent relationship types (including `morphOne`, `belongsTo`, and `morphTo`), `SoftDeletes` and custom `addGlobalScope()` / `withoutGlobalScope()` handling, multi-hop invalidation boundaries (`max_invalidation_depth` `0` through `6`), empty/all-`NULL`/negative/duplicate inputs, and `Relation::morphMap()` isolation.
- **Cross-database smoke checks**: `66 / 66` assertions passing on each of SQLite `3.54.1` (`:memory:`), MariaDB `12.3.4`, and PostgreSQL `18.6` (strict-mode `GROUP BY`, zero `pivot_*` leakage, grouped batching, `SoftDeletes` scopes, and `subquery`/`join` sorting).
- **Code style**: `composer lint:check` (Laravel Pint) passes cleanly.

## Contributing

Contributions are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) for details.

## Security

Please report security vulnerabilities privately through GitHub Security Advisories for [schtzie/laravel-flowfield](https://github.com/schtzie/laravel-flowfield/security/advisories) rather than opening a public issue.

## Contributors

[![Contributors](https://contrib.rocks/image?repo=schtzie/laravel-flowfield)](https://github.com/schtzie/laravel-flowfield/graphs/contributors)

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md) for details.
