← Back to [README](../README.md) · [Docs Index](README.md)

# Configuration and Octane

Configuration keys in `config/flowfield.php`, benchmark-backed tuning recommendations, cache key encoding, and Laravel Octane runtime setup.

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
- **`auto_warm`**: When `true`, re-warms invalidated FlowFields on the parent model after transaction commit. On non-pointer updates outside `FlowFieldBatch::defer()`, only affected fields are re-warmed; on `created`, `deleted`, `restored`, pointer reassignment, multi-hop propagation, or batched flushes, all cacheable fields (`ttl !== 0`) are re-warmed.
- **`tag_based`**: Uses cache tags (root tag + per-entity tag) when the configured store implements `TaggableStore` and reports tag support. Automatically falls back to key-by-key invalidation when unsupported or if resolving the store throws.
- **`fail_open`**: When `true`, cache driver exceptions during `get`, `put`, `remember`, `invalidate`, `invalidateAll`, or `flush` are logged via `Log::warning()` and reads fall back to live SQL queries. Pair this with a finite `cache.ttl` so any missed invalidation during an outage expires automatically once the store recovers. `LogicException` from calling `FlowFieldCache::flush()` when `tag_based` is `false` or the store does not support tags is never suppressed.
- **`max_invalidation_depth`**: Maximum parent hops followed during multi-hop invalidation (default `5`; set `0` to disable propagation past the direct parent).
- **`l1_cache`**: Enables a bounded in-request PHP array cache so repeated reads of the same field avoid hitting the backing cache store. Automatically evicted on `invalidate`, `invalidateAll`, `flush`, `flushL1()`, and `FlowFieldCache::resetMemoizedState()`.
- **`l1_max_entries`**: Maximum number of entries held in the L1 in-request cache (default `500`, clamped to at least `1`; uses FIFO eviction of the oldest inserted key when full).
- **`order_by_strategy`**: Default query strategy for `orderByFlowField()` (`'subquery'` default, or `'join'` for a derived-table `LEFT JOIN ... GROUP BY` on `HasOneOrMany` / `MorphOneOrMany` aggregates). Can be overridden per field via `#[FlowField(orderByStrategy: ...)]` or per query via the 3rd argument to `orderByFlowField($field, $direction, $orderByStrategy)` (precedence: scope argument > attribute > config). Invalid values throw `InvalidArgumentException`. When `'join'` comes from global config, `lookup`, `ofMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, and `Through` relations fall back silently to `'subquery'`; when `'join'` is set explicitly on the attribute or scope argument for those fields, `InvalidArgumentException` is thrown.

### Recommended Performance Configuration

The defaults in `config/flowfield.php` favor safety across unknown stacks. For production workloads, tune these settings for your cache store, database engine, and runtime (metrics below come from the local `2,268,820`-row `medium` benchmark in `benchmarks/results-{sqlite,mariadb,pgsql}.json`; see [Benchmarks](benchmarks.md) for full tables):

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

## How Cache Keys Work

FlowField cache keys include the connection name (defaulting to `config('database.default', 'default')` when a model leaves `$connection` unset) and percent-encode `%` (`%25`) and `:` (`%3A`) inside segments to prevent collisions across connections, IDs, or custom keys:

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

## Laravel Octane (FrankenPHP, Swoole, RoadRunner)

When `laravel/octane` is installed (`laravel/octane` is not required in `composer.json`; listeners register conditionally via `class_exists()`), `FlowFieldServiceProvider` automatically registers `Schtzie\FlowField\Listeners\ResetFlowFieldState` on these lifecycle events:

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

Example middleware for apps that switch default database connections per tenant at runtime:

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Schtzie\FlowField\Support\FlowFieldCache;
use Symfony\Component\HttpFoundation\Response;

class SwitchTenantConnection
{
    /**
     * Reset memoized FlowField metadata and L1 entries after switching connections
     * so cached keys and tag-support flags reflect the active tenant.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // ...configure the tenant database connection here

        FlowFieldCache::resetMemoizedState();

        try {
            return $next($request);
        } finally {
            FlowFieldCache::resetMemoizedState();
        }
    }
}
```

---

Previous: [Relationships and Invalidation](relationships-and-invalidation.md) · Next: [Use Cases and Limitations](use-cases-and-limitations.md)
