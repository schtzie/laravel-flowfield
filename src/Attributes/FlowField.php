<?php

namespace Schtzie\FlowField\Attributes;

use Attribute;

/**
 * Declares a cache-backed aggregate or lookup FlowField on an Eloquent model method.
 *
 * Non-repeatable and method-targeted; HasFlowFields indexes each attribute under
 * the snake_case form of its method name.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class FlowField
{
    /**
     * @param  string  $method  Aggregate or lookup method: sum, count, avg, average, min, max, exists, doesnt_exist, or lookup.
     * @param  string  $relation  Name of the Eloquent relationship method on the parent model.
     * @param  string  $column  Target column to aggregate or fetch (defaults to '*').
     * @param  array<string, mixed>  $where  AND-combined filter conditions (equality, null, whereIn, or operator clauses).
     * @param  ?int  $ttl  Cache TTL override in seconds; null uses config default and 0 bypasses cache entirely.
     * @param  ?string  $cacheKey  Optional suffix replacing the snake_case method name in cache keys.
     * @param  bool  $distinct  Apply DISTINCT to count, sum, avg, or average (sum/avg/average require column !== '*').
     * @param  string|array<int, string>|null  $ofMany  One-of-many selector for lookup fields ('latest', 'oldest', 'max', 'min', or ['column', 'min'|'max']).
     * @param  ?string  $orderByStrategy  Per-field orderByFlowField() strategy override ('subquery' or 'join'); null uses global config.
     */
    public function __construct(
        public string $method,
        public string $relation,
        public string $column = '*',
        public array $where = [],
        public ?int $ttl = null,
        public ?string $cacheKey = null,
        public bool $distinct = false,
        public string|array|null $ofMany = null,
        public ?string $orderByStrategy = null,
    ) {}
}
