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

Computes and stores cacheable FlowField values immediately (coalescing compatible aggregates on the same relation and `where` signature into one query, and skipping fields whose resolved TTL is `0` without running SQL):

```php
$customer->calcFlowFields('balance', 'entry_count');
$customer->calcFlowFields();
```

### Flush Cache (`flushFlowFields`)

Invalidates cached values for one or all fields on a record (respecting tags when `tag_based` is enabled):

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

`FlowFieldCache` exposes static helpers including `get()`, `put()`, `remember()`, `invalidate()`, `invalidateAll()`, `invalidateMany()`, `warm()`, `warmBatch()`, `flush()`, `flushL1()`, `buildKey()`, `buildKeyFromParts()`, `buildTag()`, `usesFlowFields()`, and `resetMemoizedState()`.

- `FlowFieldCache::warm()` throws `InvalidArgumentException` on unpersisted `HasFlowFields` models (`getKey() === null`) and uses single-model `calculateMany()` without `GROUP BY`.
- `FlowFieldCache::flush()` only flushes the FlowField root tag when `tag_based` is `true` and the store supports tags. When `tag_based` is `false` or the store does not support tags, it throws `LogicException` rather than wiping the application's shared cache store.
- `FlowFieldCache::flushL1()` clears only the in-request L1 array cache while keeping immutable trait and model metadata caches warm.
- `FlowFieldCache::resetMemoizedState()` clears memoized table/connection metadata, trait checks, tag-support flags, L1 values, and pending Laravel 10 `retrieved` fallbacks for runtime config switches, multi-tenant connection changes, or tests.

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

// Warm one persisted model (single-model calculateMany) or a batch (GROUP BY)
FlowFieldCache::warm($customer, ['balance']);
FlowFieldCache::warmBatch($customers, ['balance', 'entry_count']);

// Clear only in-request L1 values (keeps trait/metadata caches warm)
FlowFieldCache::flushL1();

// Flush all FlowField keys via root tag (requires tag_based: true on a taggable store)
FlowFieldCache::flush();

// Clear all memoized static state (trait flags, model metadata, tags, L1, L10 fallbacks)
FlowFieldCache::resetMemoizedState();
```

## Artisan Commands

Both commands discover concrete `App\Models\*` classes using `HasFlowFields` under `app_path('Models')` and iterate records via `chunkById(200)`. Models outside `app/Models` must be passed explicitly. Both support `--id=0` and reject `--id` when no model argument is supplied.

### Warm Cache

Precomputes and stores cacheable FlowFields (resolved `ttl !== 0`). `flowfield:warm` verifies that a targeted `--id` record exists before warming, skips fields whose resolved TTL is `0` in both full warms (via `warmBatch()`) and `--field` targeted warms, and prints a skipped notice when `--field` resolves to `0`:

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

Invalidates FlowField cache keys per record without querying unrelated tables or wiping non-FlowField entries. When `--id` is supplied, `flowfield:flush` calls `FlowFieldCache::invalidateAll()` directly without loading the record from the database:

```bash
# Invalidate FlowField entries for all discovered models in app/Models
php artisan flowfield:flush

# Invalidate FlowField entries for a specific model (selects key column only)
php artisan flowfield:flush "App\Models\Customer"

# Invalidate FlowField entries for a specific record (supports --id=0; requires model)
php artisan flowfield:flush "App\Models\Customer" --id=42
```

`flowfield:flush` does not call `FlowFieldCache::flush()`; it calls `FlowFieldCache::invalidateAll()` per record for discovered or targeted models.

---

Previous: [Docs Index](README.md) · Next: [Attributes and Filtering](attributes-and-filtering.md)
