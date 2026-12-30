<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Cache Settings
    |--------------------------------------------------------------------------
    |
    | Controls where FlowField values are stored, how epoch-based keys are
    | prefixed, and how long values persist. Set ttl to null to keep entries
    | until invalidated by model events; individual fields can override ttl
    | via #[FlowField(ttl: ...)] and use 0 to bypass cache completely.
    | Note: old-epoch keys remain until TTL expires or eviction (set a finite
    | ttl to bound storage growth under frequent invalidations/flushes).
    |
    */
    'cache' => [
        // Cache store name (null uses Laravel's default cache store).
        'store' => env('FLOWFIELD_CACHE_STORE'),

        // Prefix applied to all FlowField cache and epoch keys.
        'prefix' => 'flowfield',

        // Default TTL in seconds (null caches forever until invalidated).
        'ttl' => null,

        // Optional TTL in seconds for root and entity epoch keys (null keeps
        // rotated epochs forever; lazy atomic add() initialization still uses
        // the 5-year cap so DynamoDB/Memcached/32-bit DatabaseStore stay safe).
        // When set, must be a positive int (or digit string >= 1), clamped to
        // 157680000 (5 years). Keep epoch_ttl >= max(value ttl) to avoid
        // prematurely expiring epochs and orphaning still-live value keys.
        'epoch_ttl' => env('FLOWFIELD_CACHE_EPOCH_TTL'),

        // How many cached values to fetch per trip during batch warm/checks.
        // Default 100 works safely on all drivers (DynamoDB max is 100; lower to 25-50 if throttled).
        // Redis/Memcached can go up to 500-1000 for very large warms over slow networks.
        // Non-numeric falls back to 100; values <= 0 clamp to 1.
        'batch_size' => env('FLOWFIELD_CACHE_BATCH_SIZE', 100),
    ],

    /*
    |--------------------------------------------------------------------------
    | Auto-Warm on Invalidation
    |--------------------------------------------------------------------------
    |
    | When enabled, parent FlowFields are recalculated and written back to
    | cache immediately after invalidation (once the DB transaction commits).
    | Leave false if write latency matters more than cold-read latency.
    |
    */
    'auto_warm' => false,

    /*
    |--------------------------------------------------------------------------
    | Tag-Based Invalidation (Deprecated / Legacy)
    |--------------------------------------------------------------------------
    |
    | Kept for backwards compatibility with existing published configs.
    | FlowField now uses O(1) epoch-based cache keys on all cache stores
    | without calling Cache::tags() or Redis ZSCAN, so this flag is a no-op.
    |
    */
    'tag_based' => true,

    /*
    |--------------------------------------------------------------------------
    | Fail-Open Cache Fallback
    |--------------------------------------------------------------------------
    |
    | When enabled, cache driver errors during get, put, remember, invalidate,
    | invalidateAll, or flush are logged via Log::warning() and reads fall back
    | to live SQL queries. Pair with a finite cache.ttl so any invalidation
    | missed during an outage expires automatically once the store recovers.
    |
    */
    'fail_open' => env('FLOWFIELD_FAIL_OPEN', false),

    /*
    |--------------------------------------------------------------------------
    | Maximum Multi-Hop Invalidation Depth
    |--------------------------------------------------------------------------
    |
    | Maximum number of parent hops followed when a target model also uses
    | InvalidatesFlowFields (for example OrderLine -> Order -> Customer).
    | Set to 0 to invalidate only direct parents. Cycles are always guarded.
    |
    */
    'max_invalidation_depth' => 5,

    /*
    |--------------------------------------------------------------------------
    | L1 In-Request Memory Cache
    |--------------------------------------------------------------------------
    |
    | Caches FlowField values in a bounded per-process PHP array so repeated
    | reads of the same field within one request avoid hitting file, database,
    | or network cache stores. Automatically cleared on invalidate, flush,
    | Octane boundaries, queue worker lifecycle events, and manually via
    | FlowFieldCache::flushL1() (or resetMemoizedState() to also clear metadata).
    |
    */
    'l1_cache' => env('FLOWFIELD_L1_CACHE', true),
    'l1_max_entries' => 500,

    /*
    |--------------------------------------------------------------------------
    | Order-By Query Strategy
    |--------------------------------------------------------------------------
    |
    | Controls how scopeOrderByFlowField() computes aggregate sorting on
    | HasOneOrMany, MorphOneOrMany, BelongsToMany, MorphToMany, MorphedByMany,
    | HasManyThrough, and HasOneThrough relations:
    |   'subquery' - correlated scalar subquery (default, works for all types)
    |   'join'     - derived-table LEFT JOIN with GROUP BY for large aggregates
    |                (lookup and ofMany always use subquery)
    |
    */
    'order_by_strategy' => env('FLOWFIELD_ORDER_BY_STRATEGY', 'subquery'),

    /*
    |--------------------------------------------------------------------------
    | Model Discovery Paths
    |--------------------------------------------------------------------------
    |
    | Optional namespace-prefix => directory map used by zero-argument Artisan
    | commands (flowfield:warm, flowfield:flush, flowfield:list). Leave empty
    | to default at runtime to ['App\\Models\\' => app_path('Models')] so
    | config:cache stays portable across environments.
    |
    */
    'model_paths' => [],
];
