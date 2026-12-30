← Back to [README](../README.md) · [Docs Index](README.md)

# Getting Started

Install Laravel FlowField, declare your first FlowFields, wire event-driven invalidation, and operate caches manually or via Artisan.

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

## Manual Operations

Use these helpers when you want to recompute values on demand, clear cached entries, inspect parsed attribute metadata, or talk to the cache layer directly.

### Force Recalculate (`calcFlowFields`)

Computes and stores cacheable FlowField values immediately via `FlowFieldCache::warm()` (coalescing compatible aggregates on the same relation and `where` signature into one query, and skipping fields whose resolved TTL is `0` without running SQL). Throws `InvalidArgumentException` on unpersisted models (`getKey() === null`):

```php
$customer->calcFlowFields('balance', 'entry_count');
$customer->calcFlowFields();
```

### Flush Cache (`flushFlowFields`)

Invalidates cached values for one or all fields on a persisted record (throws `InvalidArgumentException` when `getKey() === null`). Calling `flushFlowFields()` with no arguments delegates directly to `FlowFieldCache::invalidateAll()` for an O(1) entity-epoch rotation. Passing specific field names invalidates each field via `FlowFieldCache::invalidate()` and short-circuits on the first cache store failure when `fail_open` is `true`:

```php
$customer->flushFlowFields('balance');
$customer->flushFlowFields();
```

### Inspect Definitions (`getFlowFieldDefinitions`)

Callable statically or on a model instance to inspect the parsed `FlowFieldDefinition` objects registered via `#[FlowField]`:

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
$definitions['balance']->ttl;             // null (uses global config)
$definitions['balance']->cacheKey;        // null
$definitions['balance']->orderByStrategy; // null (or 'subquery' / 'join')
```

### Direct Cache Helper (`FlowFieldCache`)

`FlowFieldCache` exposes static helpers including `get()`, `put()`, `remember()`, `invalidate()`, `invalidateAll()`, `invalidateMany()`, `warm()`, `warmBatch()`, `flush()`, `flushL1()`, `buildKey()`, `buildKeyFromParts()`, `buildTag()`, `usesFlowFields()`, `usesInvalidatesFlowFields()`, and `resetMemoizedState()`.

- `FlowFieldCache::warm()` throws `InvalidArgumentException` on unpersisted `HasFlowFields` models (`getKey() === null`), snapshots or atomically initializes epochs before SQL, runs single-model `calculateMany()` without `GROUP BY`, and writes results via TTL-grouped chunked `putMany()`.
- `FlowFieldCache::invalidate($modelClass, $id, $field, $connection)` bypasses in-process L1 epoch caches and reads current root and entity epochs from L2 so a stale L1 epoch never forgets the wrong L2 key.
- `FlowFieldCache::flush()` rotates the root epoch token in O(1) across all cache stores (including `array`, `file`, `database`, Memcached, and Redis) without calling `Cache::tags()` or wiping unrelated application keys. It honors `flowfield.cache.epoch_ttl` when configured and never throws `LogicException` on untagged stores.
- `FlowFieldCache::flushL1()` clears only the in-request L1 value and epoch caches (and their TTL timestamps) while keeping immutable trait and model metadata caches warm.
- `FlowFieldCache::resetMemoizedState()` clears memoized table/connection metadata, trait checks, relation base-where checks, local relation pointer metadata, `FlowFieldCalculator` concrete-model checks, L1 values and epochs, failure state, and pending Laravel 10 `retrieved` fallbacks for runtime config switches, multi-tenant connection changes, or tests.

```php
use Schtzie\FlowField\Support\FlowFieldCache;

// Read and write a single field directly
$cached = FlowFieldCache::get($customer, 'balance');
FlowFieldCache::put($customer, 'balance', 1250.75, 3600);

// Invalidate one field (pass the custom cacheKey suffix if configured),
// all fields for one record, or many records at once.
FlowFieldCache::invalidate(Customer::class, $customer->id, 'balance');
FlowFieldCache::invalidateAll(Customer::class, $customer->id);
FlowFieldCache::invalidateMany(Customer::class, [$customerA->id, $customerB->id]);

// Warm one persisted model (single-model calculateMany) or a batch (GROUP BY; pass true as 3rd arg to skip cached keys)
FlowFieldCache::warm($customer, ['balance']);
FlowFieldCache::warmBatch($customers, ['balance', 'entry_count']);
FlowFieldCache::warmBatch($customers, ['balance', 'entry_count'], onlyMissing: true);

// Clear only in-request L1 values (keeps trait/metadata caches warm)
FlowFieldCache::flushL1();

// Flush all FlowField entries in O(1) by rotating the root epoch (works on all stores)
FlowFieldCache::flush();

// Clear all memoized static state (trait flags, model metadata, L1, epochs, L10 fallbacks)
FlowFieldCache::resetMemoizedState();
```

## Artisan Commands

All commands discover concrete `HasFlowFields` models from `.php` files under `config('flowfield.model_paths')` (defaulting at runtime to `App\Models\` under `app_path('Models')` when empty; see [Model Discovery Paths](configuration-and-octane.md#model-discovery-paths) for custom paths and `config:cache` notes). `flowfield:warm` and `flowfield:flush` support `--id=0` and reject `--id` when no model argument is supplied. `flowfield:warm` also requires a `model` argument whenever `--field` is supplied.

### Inspect Definitions (`flowfield:list`)

Lists declared FlowFields, resolved TTLs, effective `orderByStrategy` (reporting `'subquery'` for `lookup` and `ofMany` fields even when global `order_by_strategy` is `'join'`), cache keys, `where` clauses, `[v2.0 deprecation]` warnings, and configuration diagnostics:

- **`[v2.0 deprecation]` warnings**: `lookup` with `column: '*'`, `distinct: true` on non-distinct methods, and `sum`/`avg`/`average` with `column: '*'`.
- **`[warning]` diagnostics**: `count` with `distinct: true` and `column: '*'` (ignored because `COUNT(DISTINCT *)` is invalid SQL), duplicate `cacheKey` collisions on the same model, missing relation methods, invalid `ofMany` selectors, and estimated worst-case encoded key lengths exceeding `220` bytes (Memcached enforces a `250`-byte limit).

```bash
php artisan flowfield:list
php artisan flowfield:list "App\Models\Customer" --json
```

### Warm Cache

Precomputes and stores cacheable FlowFields (resolved `ttl !== 0`). `flowfield:warm` requires a `model` argument with `--id` or `--field`, verifies that a targeted `--id` record exists before warming, skips `ttl: 0` fields (and skips models whose declared fields all resolve to `ttl: 0` without querying the table), supports `--missing` to skip entries already present in cache via `warmBatch(..., true)`, and accepts `--chunk=200` to tune chunk size:

```bash
# Warm all discovered models
php artisan flowfield:warm

# Warm only cache-missing fields in chunks of 500
php artisan flowfield:warm "App\Models\Customer" --missing --chunk=500

# Warm a specific record (supports --id=0; requires model)
php artisan flowfield:warm "App\Models\Customer" --id=42

# Warm a specific field (requires model; validated against definitions; skips ttl: 0)
php artisan flowfield:warm "App\Models\Customer" --field=balance
```

### Flush Cache

Invalidates FlowField cache keys per record without querying unrelated tables or wiping non-FlowField entries. For whole-model flushes, `flowfield:flush` runs a read-only `getMultiple()` epoch existence check per 200-row chunk so cold, uncached rows are skipped without minting new epoch keys, then rotates epochs only for cached IDs via `FlowFieldCache::invalidateMany()`. If the cache store fails (even with `fail_open: true`), `flowfield:flush` aborts the remaining chunks and exits with a non-zero status code. When `--id` is supplied, it calls `FlowFieldCache::invalidateAll()` directly without loading the record from the database:

```bash
# Invalidate FlowField entries for all discovered models (configured model_paths, defaulting to app/Models)
php artisan flowfield:flush

# Invalidate FlowField entries for a specific model (selects key column only; skips cold rows)
php artisan flowfield:flush "App\Models\Customer"

# Invalidate FlowField entries for a specific record (supports --id=0; requires model)
php artisan flowfield:flush "App\Models\Customer" --id=42
```

`flowfield:flush` does not call `FlowFieldCache::flush()`; it invalidates per record for discovered or targeted models.

---

Previous: [Docs Index](README.md) · Next: [Attributes and Filtering](attributes-and-filtering.md)
