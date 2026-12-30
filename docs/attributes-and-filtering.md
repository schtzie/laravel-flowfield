← Back to [README](../README.md) · [Docs Index](README.md)

# Attributes and Filtering

Full reference for the `#[FlowField]` attribute, aggregate methods, `lookup` / `ofMany`, `where` filters, `distinct`, `ttl: 0`, and bulk field reads.

## The `#[FlowField]` Attribute Reference

`#[FlowField]` is non-repeatable and targets methods (`Attribute::TARGET_METHOD`).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `method` | `string` | *(required)* | `sum`, `count`, `avg`, `average` (alias for `avg`), `min`, `max`, `exists`, `doesnt_exist`, or `lookup` |
| `relation` | `string` | *(required)* | Name of the Eloquent relationship method |
| `column` | `string` | `'*'` | Column to aggregate or fetch |
| `where` | `array` | `[]` | Filter conditions (see [Filtering](#filtering)) |
| `ttl` | `?int` | `null` | Cache TTL override in seconds (`>= 0`); `null` uses `config('flowfield.cache.ttl')`, `0` disables caching, and negative values throw `InvalidArgumentException` |
| `cacheKey` | `?string` | `null` | Custom cache key suffix |
| `distinct` | `bool` | `false` | Apply `DISTINCT` to `count`, `sum`, `avg`, and `average` (`sum`, `avg`, and `average` require `column !== '*'`) |
| `ofMany` | `string\|array\|null` | `null` | One-of-many selector for `lookup` fields |
| `orderByStrategy` | `?string` | `null` | Per-field `orderByFlowField()` strategy override (`'subquery'` or `'join'`); `null` uses `config('flowfield.order_by_strategy')`. Invalid values and explicit `'join'` on `lookup`, `ofMany`, or unsupported aggregate methods throw `InvalidArgumentException` |

## Aggregate Methods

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

In `calculate()`, `calculateMany()`, and `calculateBatch()`, `sum` returns `0` when no rows match, `count` returns an integer (`0` when no rows match), `exists` returns `false`, `doesnt_exist` returns `true`, and `avg`, `average`, `min`, and `max` return `null`. The `lookup` method calls `->value($column)` on the relation query and returns `null` when no related record exists. Note that PDO may return non-empty `DECIMAL` values from `sum`, `avg`, `average`, `min`, and `max` as numeric strings.

## Lookup FlowField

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

For `lookup` fields, specifying an explicit column name is recommended. In `v1.3.0`, `column: '*'` still works in `calculate()` / `ofMany` (`->value('*')`) for SemVer safety, while throwing in `orderByFlowField()` and emitting a `[v2.0 deprecation]` warning in `flowfield:list`.

## One-of-Many (`ofMany`)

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
| `['col', 'agg']` | `hasOne()->ofMany($col, $agg)` | Custom aggregate column (`'min'` or `'max'`, case-insensitive; ties broken by primary key) |

`ofMany` supports both `HasOneOrMany` and polymorphic (`MorphOneOrMany`) relations (including `Relation::morphMap()` aliases). `FlowFieldDefinition::getRelevantColumns(?string $relatedKeyName = null)` tracks `$relatedKeyName ?? 'id'` for `'latest'` and `'oldest'` (matching SQL primary-key ordering) and tracks `'col'` for `['col', 'agg']`.

## Filtering

Pass filter rules as an associative array in `where`. All conditions are combined with `AND`; integer-indexed lists and non-operator arrays fall back to `whereIn()`.

### Scalar Equality

```php
// WHERE type = 'invoice'
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', where: ['type' => 'invoice'])]
protected function totalInvoiced(): Attribute { ... }
```

### Array (`whereIn`)

```php
// WHERE status IN ('pending', 'processing')
#[FlowField(method: 'count', relation: 'orders', where: ['status' => ['pending', 'processing']])]
protected function openOrderCount(): Attribute { ... }
```

### Comparison Operators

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
| `date` | `['date', '2026-01-15']` or `['date', '>=', '2026-01-15']` | 2 elements, or 3 elements where element 2 is one of `=`, `>`, `<`, `>=`, `<=`, `!=`, `<>`; value must be `string`, `DateTimeInterface`, or `null` | `whereDate($col, ...)` |

Operator names are matched case-insensitively. When an exact lowercase operator name has the wrong element count or invalid arguments (for example, a non-array value for `not_in` or an unsupported comparison operator in a 3-element `date` clause), `FlowFieldDefinition` throws `InvalidArgumentException`. Uppercase or mixed-case operator names with wrong arity or invalid arguments (for example, `['NOT_IN', 'draft']` or `['BETWEEN', 10]`) fall back to `whereIn()` instead of throwing.

`ilike` is intentionally omitted because it is PostgreSQL-specific; `like` is already case-insensitive on SQLite and default MariaDB/MySQL collations. On PostgreSQL, place `->where('column', 'ilike', 'pattern')` directly inside the relationship method:

```php
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Schtzie\FlowField\Attributes\FlowField;

/**
 * Inside your parent model class: scope the relationship directly
 * when PostgreSQL-specific ilike is required.
 */
public function invoiceEntries(): HasMany
{
    return $this->hasMany(LedgerEntry::class)
        ->where('reference', 'ilike', 'inv-%');
}

#[FlowField(method: 'count', relation: 'invoiceEntries')]
protected function invoiceEntryCount(): Attribute
{
    return Attribute::make(get: fn () => null);
}
```

### Between and Not Between

```php
// WHERE amount BETWEEN 100 AND 999
#[FlowField(method: 'count', relation: 'entries', where: ['amount' => ['between', 100, 999]])]
protected function midRangeCount(): Attribute { ... }

// WHERE amount NOT BETWEEN 100 AND 999
#[FlowField(method: 'count', relation: 'entries', where: ['amount' => ['not_between', 100, 999]])]
protected function outsideRangeCount(): Attribute { ... }
```

### Not In

```php
// WHERE status NOT IN ('cancelled', 'draft')
#[FlowField(method: 'count', relation: 'orders', where: ['status' => ['not_in', ['cancelled', 'draft']]])]
protected function activeOrderCount(): Attribute { ... }
```

### Date and Date Ranges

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

### `whereNull` and `whereNotNull`

```php
// WHERE voided_at IS NULL
#[FlowField(method: 'count', relation: 'entries', where: ['voided_at' => null])]
protected function activeEntryCount(): Attribute { ... }

// WHERE voided_at IS NOT NULL
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', where: ['voided_at' => ['not_null']])]
protected function voidedTotal(): Attribute { ... }
```

### Combining Conditions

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

## Distinct Aggregates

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

For `sum`, `avg`, `average`, and `count`, `distinct: true` applies only when `column !== '*'`. When `column` is `'*'`, `distinct` is ignored (`COUNT(*)` instead of invalid `COUNT(DISTINCT *)`), and `flowfield:list` reports a warning so you can specify an explicit column name.

## No-Cache Mode (`ttl: 0`)

Set `ttl: 0` on `#[FlowField]` or set `'ttl' => 0` in `config/flowfield.php` to bypass both L1 and L2 cache reads and writes. The value is calculated directly from the database on every access. A field with an explicit positive `ttl` (for example, `ttl: 300`) still caches when global `cache.ttl` is `0`. `FlowFieldCache::resolveTtl()` accepts non-negative integers, digit-only strings (for example from `.env`), or `null`, and throws `InvalidArgumentException` on negative, non-numeric, or overflowing values.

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

- `calcFlowFields()`, `FlowFieldCache::warm()`, `FlowFieldCache::warmBatch()`, `withFlowFields()` (Laravel 11+), `auto_warm`, and `flowfield:warm` skip fields whose resolved TTL is `0` before executing SQL (when `--field` targets a `ttl: 0` field, or when every field on a model resolves to `ttl: 0`, `flowfield:warm` prints a skipped notice without querying the table).
- Event-driven `invalidateAll()` still rotates the entity epoch even when `config('flowfield.cache.ttl') = 0`, so stale keys from earlier positive TTLs or fields with positive attribute overrides are invalidated on write. With `fail_open: false`, a cache store outage during a write event can still throw an exception.
- Finite positive `ttl` values expire entries in both L2 (`$store->put($key, $value, $ttl)`) and the in-request L1 array cache (tracked per entry via `Carbon::now()`, compatible with `Carbon::setTestNow()`). Entries with `ttl: null` stay in L1 until invalidation, FIFO eviction (`l1_max_entries`), `flushL1()`, or Octane/Queue lifecycle resets.

## Bulk Access (`getFlowFieldValues`)

Retrieve multiple FlowField values as an associative array in the requested field order. `getFlowFieldValues()` delegates to `FlowFieldCache::rememberMany()`, which computes `ttl: 0` fields in one coalesced `calculateMany()` query, reads root and entity epochs in one `getMultiple()` call, fetches all cacheable field keys in one `getMultiple()` call (honoring fresh L1 hits), computes only cache misses via coalesced `calculateMany()`, and writes misses back via TTL-grouped chunked `putMany()`:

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

For full `JsonResource`, pagination, and `withFlowFields()` patterns, see [Queries and API Resources](queries-and-api-resources.md).

---

Previous: [Getting Started](getting-started.md) · Next: [Queries and API Resources](queries-and-api-resources.md)
