← Back to [README](../README.md) · [Docs Index](README.md)

# Configuration and Octane

Configuration keys in `config/flowfield.php`, benchmark-backed tuning recommendations, cache key encoding, and Laravel Octane runtime setup.

## Configuration

All settings live in `config/flowfield.php`.

```php
return [
    'cache' => [
        'store'      => env('FLOWFIELD_CACHE_STORE'),
        'prefix'     => 'flowfield',
        'ttl'        => null,
        'batch_size' => env('FLOWFIELD_CACHE_BATCH_SIZE', 100),
    ],

    'auto_warm' => false,
    'tag_based' => true,
    'fail_open' => env('FLOWFIELD_FAIL_OPEN', false),
    'max_invalidation_depth' => 5,
    'l1_cache' => env('FLOWFIELD_L1_CACHE', true),
    'l1_max_entries' => 500,
    'order_by_strategy' => env('FLOWFIELD_ORDER_BY_STRATEGY', 'subquery'),
    'model_paths' => [],
];
```

- **`cache.store`**: Cache store name (`null` uses Laravel's default store).
- **`cache.prefix`**: Prefix prepended to all FlowField cache and epoch keys.
- **`cache.ttl`**: Default TTL in seconds (`null` stores forever until invalidated; `0` disables caching globally for fields that inherit `null`; negative or non-integer values throw `InvalidArgumentException`). Individual fields can override via `#[FlowField(ttl: ...)]`, so an explicit positive `ttl` still caches even when global `cache.ttl` is `0`. Even when `cache.ttl` is `0`, event-driven `invalidateAll()` still rotates the entity epoch so stale keys or positive field overrides are removed (under `fail_open: false`, a store outage on write still throws). Positive TTLs expire entries in the L2 store only; the in-request L1 array cache has no timer-based expiry and clears on invalidation, FIFO eviction, `flushL1()`, or Octane's `ResetFlowFieldState`. Note: invalidated/flushed old-epoch keys remain in the store until their TTL expires or eviction; use a finite `cache.ttl` when memory growth under frequent invalidations matters.
- **`cache.batch_size`**: Controls how many cache items FlowField asks for in a single trip when checking many records at once (`FLOWFIELD_CACHE_BATCH_SIZE`, default `100`). Empty or non-numeric values fall back to `100`, while `0` or negative numbers are clamped to `1` (one item per trip). See [Cache Batch Size Guide](#cache-batch-size-guide) for a plain-language explanation and per-driver recommendations.
- **`auto_warm`**: When `true`, re-warms invalidated FlowFields on the parent model after transaction commit. On non-pointer updates outside `FlowFieldBatch::defer()`, only affected fields are re-warmed; on `created`, `deleted`, `restored`, pointer reassignment, multi-hop propagation, or batched flushes, all cacheable fields (`ttl !== 0`) are re-warmed.
- **`tag_based`**: Deprecated / legacy no-op kept for backwards compatibility with existing published configs. FlowField now uses O(1) epoch-based cache keys on every store without calling `Cache::tags()` or Redis `ZSCAN`.
- **`fail_open`**: When `true`, cache driver exceptions during `get`, `put`, `remember`, `invalidate`, `invalidateAll`, or `flush` are logged via `Log::warning()` and reads fall back to live SQL queries. Pair this with a finite `cache.ttl` so any missed invalidation during an outage expires automatically once the store recovers.
- **`max_invalidation_depth`**: Maximum parent hops followed during multi-hop invalidation (default `5`; set `0` to disable propagation past the direct parent).
- **`l1_cache`**: Enables a bounded in-request PHP array cache so repeated reads of the same field avoid hitting the backing cache store. Automatically evicted on `invalidate`, `invalidateAll`, `flush`, `flushL1()`, and `FlowFieldCache::resetMemoizedState()`.
- **`l1_max_entries`**: Maximum number of entries held in the L1 in-request cache (default `500`, clamped to at least `1`; uses FIFO eviction of the oldest inserted key when full).
- **`order_by_strategy`**: Default query strategy for `orderByFlowField()` (`'subquery'` default, or `'join'` for a derived-table `LEFT JOIN ... GROUP BY` on aggregate methods across `HasOneOrMany`, `MorphOneOrMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough`). Can be overridden per field via `#[FlowField(orderByStrategy: ...)]` or per query via the 3rd argument to `orderByFlowField($field, $direction, $orderByStrategy)`. Invalid values and directions throw `InvalidArgumentException`. When `'join'` comes from global config, `lookup` and `ofMany` fall back silently to `'subquery'`; explicit `'join'` on `lookup` or `ofMany` throws `InvalidArgumentException`.
- **`model_paths`**: Optional `namespace => directory` map used by zero-argument Artisan commands (`flowfield:warm`, `flowfield:flush`, `flowfield:list`). Defaults to `[]`, which resolves at runtime to `['App\\Models\\' => app_path('Models')]`. See [Model Discovery Paths](#model-discovery-paths) below for modular layouts and `config:cache` notes.

### Model Discovery Paths

Zero-argument Artisan commands (`flowfield:warm`, `flowfield:flush`, `flowfield:list`) scan directories listed in `config('flowfield.model_paths')` via `BaseFlowFieldCommand::discoverModels()`.

Leaving `'model_paths' => []` (the default) tells `discoverModels()` to fall back at runtime to `['App\\Models\\' => app_path('Models')]`. The config value ships empty so `php artisan config:cache` does not bake a build-machine path into the cached config file.

For modular or DDD applications with models outside `app/Models`, map each PSR-4 namespace prefix to its directory:

```php
// config/flowfield.php
'model_paths' => [
    'App\\Models\\' => app_path('Models'),
    'App\\Domain\\Billing\\Models\\' => app_path('Domain/Billing/Models'),
    'Modules\\Inventory\\Models\\' => base_path('modules/Inventory/Models'),
],
```

When `model_paths` is non-empty, `App\Models\` is not appended automatically. Include `'App\\Models\\' => app_path('Models')` explicitly if you still have FlowField models there.

Discovery behavior:

- Non-string keys, non-string or empty directory values, and nonexistent directories are skipped.
- Each directory path is canonicalized via `realpath()` before scanning recursively with `File::allFiles()`.
- Trailing backslashes on namespace prefixes are normalized, and discovered class names are deduplicated.
- Files are never loaded with `require` or `include`. Discovery derives class names from relative paths and checks them with `class_exists()`, relying on Composer autoloading, then filters to concrete `Model` subclasses that use `HasFlowFields`.
- If you run `php artisan config:cache` in production with `app_path()` or `base_path()` inside `model_paths`, PHP evaluates those helpers when the cache is built and stores absolute paths. Keep them aligned with the deployment path, or rebuild `config:cache` during deploy.

### Cache Batch Size Guide

Think of `cache.batch_size` like carrying items out of a warehouse in boxes. Walking back and forth one item at a time takes forever, while trying to carry everything in one giant pile risks dropping it or blocking the doorway. Boxes of `100` items are a safe, steady middle ground.

When FlowField checks many cached values at once (for example, when warming a list of hundreds of records with `withFlowFieldsIfMissing()` or `flowfield:warm --missing`), `cache.batch_size` sets how many keys it asks the cache for in a single trip (via PSR-16 `getMultiple()`).

What to keep in mind:

- **Single-record reads are not affected in normal use**: When you read a single record (`get()` or `remember()`), FlowField only checks at most **2 small tracker keys** (the root epoch key and that record's epoch key, or fewer if they are already cached in memory for the current request). Single-field invalidation (`invalidate()`) checks the same 2 tracker keys. Setting `batch_size` to `1` would split even those 2 tracker keys into 2 separate trips, so avoid setting it to `1`.
- **Too low (`1` to `5`)**: FlowField makes many tiny trips back and forth to the cache, which slows down batch lookups and warming.
- **Too high**: Some cache services reject oversized requests, keep the cache server busy longer for other users, or force more items to be reloaded together if a request hits an error.
- **Default (`100`)**: A safe, balanced choice that works out of the box on every supported cache store. Most apps never need to change it.
- **Invalid values**: FlowField checks the configured value in `FlowFieldCache::cacheBatchSize()` before splitting a batch:
  - **Empty, unset, or non-numeric** (for example, leaving `FLOWFIELD_CACHE_BATCH_SIZE=` blank in `.env` or typing `'invalid'`): falls back to the default `100`.
  - **`0` or negative** (for example, `0` or `-5`): clamped to `1`, **not** reset to `100`. Accidentally setting `0` turns every batch lookup into slow one-item-at-a-time trips, so leave the setting unset instead of setting it to `0`.

If you want to change it, set `FLOWFIELD_CACHE_BATCH_SIZE` in `.env` (optional since `100` is already the default):

```dotenv
FLOWFIELD_CACHE_BATCH_SIZE=100
```

#### Recommended Values by Cache Driver

| Cache Driver | Recommended `batch_size` | Plain-Language Reason |
|---|---|---|
| **DynamoDB** | `100` (never higher); `25` to `50` under throttling | DynamoDB allows at most `100` items per batch request (`BatchGetItem`), and Laravel's DynamoDB driver sends each batch straight through without splitting it. Lower to `25` to `50` if you see throttling or store large values. |
| **Redis (standalone / Sentinel)** | `100` (default); `500` to `1000` only if measured | Standalone and Sentinel Redis fetch each batch in one `mget` command. Keeping batches at `100` keeps each request quick so Redis stays responsive for other users. Only raise it to `500` to `1000` if you warm thousands of records over a slower network and measure an improvement. |
| **Redis Cluster (`PredisClusterConnection`)** | `100` (default) | Laravel's `PredisClusterConnection` already fetches keys one by one across cluster nodes instead of using `mget`, so raising `batch_size` does not reduce network trips. |
| **Memcached** | `100` (default); `500` to `1000` on reliable networks | If a batch request returns an error, Laravel's Memcached driver treats the entire batch as missing. Keeping `batch_size` at `100` limits how many items have to be reloaded at once. You can raise it to `500` to `1000` on reliable networks if large warms feel slow. |
| **MongoDB** | `100` (default) | A safe balance for group lookups. |
| **File / Array / Database** | `100` (default) | Safe and balanced out of the box (the database driver runs one `whereIn` query per batch; the file and array drivers already read keys one by one inside each batch). |

### Recommended Performance Configuration

The defaults in `config/flowfield.php` favor safety across unknown stacks. For production workloads, tune these settings for your cache store, database engine, and runtime. Metrics below cite both the `8`-core / `5.9 GB` local container (`benchmarks/results-{sqlite,mariadb,pgsql}.json`) and the `2` vCPU / `1.94 GB` Linux VPS (`benchmarks/results-vps-{sqlite,mariadb,pgsql}.json`) on the `20,046,720`-row `medium` workload (`v1.2.0`, `concurrency = 1`, sequential single-process CLI; see [Benchmarks](benchmarks.md) for full tables):

| Setting | Recommended Value | Measured Evidence & Rationale |
|---|---|---|
| `cache.store` | `'redis'` or `'memcached'` | On the local container (macOS virtiofs), warm L2 Redis reads (`45.80 ms` to `70.06 ms`) ran `3.4x` to `5.0x` faster than `file` cache (`223.36 ms` to `236.81 ms`), and `flowfield:flush` (`1,000` items) ran `12.0x` to `20.6x` faster. On native Linux disk (VPS), warm `file` reads (`10.62 ms` to `11.48 ms`) beat loopback Redis (`20.20 ms` to `25.64 ms`) and `flowfield:flush` was roughly equal (`193.42 ms` to `217.10 ms` vs `229.90 ms` to `238.97 ms`), while Redis still beat `file` on `flowfield:warm` (`1.26x` to `1.41x` faster on VPS; `1.4x` to `1.6x` on local). Use Redis or Memcached whenever you need shared multi-worker/Octane state; never use `'array'` on Octane. |
| `l1_cache` | `true` (FPM, FrankenPHP, RoadRunner, Swoole non-coroutine) / `false` (Swoole coroutine) | Repeated in-request reads hit L1 in `3.78 ms` to `5.25 ms` vs `45.80 ms` to `70.06 ms` on Redis L2 locally (`11.4x` to `13.4x` faster), and in `2.58 ms` to `2.67 ms` vs `20.20 ms` to `25.64 ms` on the VPS (`7.7x` to `9.6x` faster). Turn `l1_cache` off in Swoole coroutine mode because concurrent coroutines share PHP process memory. |
| `tag_based` | Deprecated no-op | Kept for config backwards compatibility. Epoch-based cache keys provide O(1) `invalidateAll()` and `FlowFieldCache::flush()` on all stores without cache tags or Redis `ZSCAN`. |
| `order_by_strategy` | Per-field `orderByStrategy` override; `'subquery'` default; benchmark `'join'` on target hardware | On the `8`-core / `5.9 GB` container with PostgreSQL `18.6` (`20.05M` rows), `'join'` beat `'subquery'` by `2.15x` on `sum` (`1,555.08 ms` vs `3,348.19 ms`) and `1.61x` on `doesnt_exist` (`987.94 ms` vs `1,588.02 ms`), while `'subquery'` was faster on `distinct_sum`. On the `2` vCPU / `1.94 GB` Linux VPS, PostgreSQL `18.7` favored `'subquery'` on all three metrics, while MariaDB `13.0.2` favored `'join'` on `doesnt_exist` (`1.87x`) and `distinct_sum` (`1.16x`). SQLite favored `'subquery'` on both hosts. |
| `auto_warm` | `false` default; `true` only for read-heavy hot parents | Re-warming on every commit adds SQL work to write paths. When you enable `auto_warm` or run bulk updates, wrap writes in `FlowFieldBatch::defer()` to deduplicate invalidations and batch parent reloads (in the `v1.2.0` `concurrency = 1` tagged-cache benchmark below, flushes dropped from `500` to `3`). On the local container, mass writes dropped `-18.7%` to `-22.3%` (`1,983.88 ms` to `1,612.33 ms` SQLite, `846.03 ms` to `657.10 ms` MariaDB, `1,124.50 ms` to `874.86 ms` PostgreSQL). On the Linux VPS, they dropped `-25.8%` to `-30.6%` (`210.25 ms` to `149.02 ms` SQLite, `362.66 ms` to `251.65 ms` MariaDB, `342.69 ms` to `254.42 ms` PostgreSQL). |
| `fail_open` | `false` default; `true` only with finite `cache.ttl` | Keeps reads serving live SQL during a cache outage. Pair with a finite `cache.ttl` so missed invalidations expire automatically once the store recovers. |
| `max_invalidation_depth` | `0` if single-hop only; `5` default for multi-hop trees | Setting `0` skips loading grandparent models when you do not declare multi-hop FlowFields. |

Recommended production `.env` baseline (standard PHP-FPM, FrankenPHP, RoadRunner, or Swoole non-coroutine with Redis):

```dotenv
FLOWFIELD_CACHE_STORE=redis
FLOWFIELD_L1_CACHE=true
FLOWFIELD_FAIL_OPEN=false
# Benchmark 'join' on your target host (or override per field via orderByStrategy) before switching from 'subquery'
FLOWFIELD_ORDER_BY_STRATEGY=subquery
```

Three query-level practices pair with this configuration:

1. Use `withFlowFields()` (or `FlowFieldCache::warmBatch()`) on list endpoints instead of per-model reads. Across 100 customers with `BelongsToMany`, `HasManyThrough`, and `HasOneThrough` fields on `20.05M` rows, grouped batching ran `3` queries with zero `pivot_*` columns selected (`141.49 ms` SQLite, `185.68 ms` MariaDB, `508.70 ms` PostgreSQL locally; `274.13 ms` SQLite, `191.74 ms` MariaDB, `432.27 ms` PostgreSQL on the VPS).
2. Avoid `ttl: 0` on list or API Resource endpoints because every read bypasses both L1 and L2 caches and runs live SQL.
3. Add a composite index on `(foreign_key, order_column, primary_key)` for tables queried with `orderByFlowField()` on `lookup` or `ofMany` fields (`555.08 ms` SQLite, `7,531.49 ms` MariaDB, `1,747.65 ms` PostgreSQL locally; `1,284.95 ms` SQLite, `4,281.28 ms` MariaDB, `1,384.53 ms` PostgreSQL on the VPS at `20.05M` rows).

## How Cache Keys Work

FlowField cache keys embed random root and per-entity epoch tokens, include the connection name (defaulting to `config('database.default', 'default')` when a model leaves `$connection` unset), and percent-encode `%` (`%25`) and `:` (`%3A`) inside segments to prevent collisions across connections, IDs, or custom keys:

```text
{prefix}:{rootEpoch}:{connection}:{table}:{id}:{entityEpoch}:{field_name}

Epoch keys (stored forever directly on the store, never via Cache::tags()):
  {prefix}:__epoch__:root
  {prefix}:__epoch__:{connection}:{table}:{id}

Examples:
  flowfield:e4f8a9c1b2d307152:mysql:customers:42:ea7b3c9d0e1f24680:balance
  flowfield:e4f8a9c1b2d307152:mysql:customers:42:ea7b3c9d0e1f24680:entry_count
  flowfield:e4f8a9c1b2d307152:mysql:posts:7:e91c2b3a4d5e6f708:comment_count
```

The `cacheKey` parameter overrides `{field_name}`:

```php
#[FlowField(method: 'sum', relation: 'entries', column: 'amount', cacheKey: 'bal')]
protected function balance(): Attribute { ... }
// Key: flowfield:{rootEpoch}:mysql:customers:42:{entityEpoch}:bal
```

Epoch tokens use a leading `'e'` followed by 16 random hex characters (`'e'.bin2hex(random_bytes(8))`) so evicted epoch keys never reset to an earlier token and `RedisStore` never coerces tokens as numeric strings. Old-epoch keys remain in the store until their TTL expires or eviction (set a finite `cache.ttl` to bound memory when `ttl` would otherwise be `null`). `FlowFieldCache::buildTag()` remains available and returns `{prefix}:{connection}:{table}:{id}`.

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
- **Dynamic multi-tenant connections or runtime config switches**: call `FlowFieldCache::resetMemoizedState()` in your tenant-switching middleware so `$modelMetaCache`, `$usesFlowFieldsCache`, `$usesInvalidatesFlowFieldsCache`, `$l1Cache`, `$l1RootEpochs`, `$l1EntityEpochs`, and pending Laravel 10 retrieved fallbacks are cleared (`HasFlowFields::$flowFieldRegistry` stays warm).
- **DynamoDB cache driver (`aws/aws-sdk-php` optional)**: FlowField's epoch-based `flush()` avoids `DynamoDbStore::flush()` (which throws `RuntimeException`), and `cache.batch_size` defaults to `100` to respect `BatchGetItem` limits. Always configure a finite `cache.ttl` on DynamoDB (Laravel's `DynamoDbStore::forever()` double-offsets `Carbon::now()->addYears(5)->getTimestamp()` inside `toTimestamp()` / `availableAt()`, and DynamoDB TTL deletion runs asynchronously). Note `DynamoDbStore::many()` sets `'ConsistentRead' => false` and ignores `UnprocessedKeys`; `warmBatch(onlyMissing: true)` re-checks missing root epochs via single-key `get()`, while dropped per-entity epochs may recompute that single entity. Lower `FLOWFIELD_CACHE_BATCH_SIZE` under throttling (see [Cache Batch Size Guide](#cache-batch-size-guide)).
- **MongoDB cache driver (`ext-mongodb` and `mongodb/laravel-mongodb` optional)**: create the TTL index once using `Cache::store('mongodb')->createTTLIndex()` (see the MongoDB Laravel docs) so expired FlowField and old-epoch documents clear automatically.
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
