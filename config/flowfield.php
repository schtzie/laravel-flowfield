<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Cache Settings
    |--------------------------------------------------------------------------
    |
    | Controls where FlowField values are stored, how keys and tags are
    | prefixed, and how long values persist. Set ttl to null to keep entries
    | until invalidated by model events; individual fields can override ttl
    | via #[FlowField(ttl: ...)] and use 0 to bypass cache completely.
    |
    */
    'cache' => [
        // Cache store name (null uses Laravel's default cache store).
        'store' => env('FLOWFIELD_CACHE_STORE'),

        // Prefix applied to all FlowField cache keys and tags.
        'prefix' => 'flowfield',

        // Default TTL in seconds (null caches forever until invalidated).
        'ttl' => null,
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
    | Tag-Based Invalidation
    |--------------------------------------------------------------------------
    |
    | Uses root and per-entity cache tags when the configured store supports
    | tagging (for example Redis or Memcached). Automatically falls back to
    | key-by-key invalidation on untagged drivers.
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
    | LogicException on untagged FlowFieldCache::flush() is never suppressed.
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
    | or network cache stores. Automatically cleared on invalidate, flush, and
    | FlowFieldCache::resetMemoizedState() (call on Octane request boundaries).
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
