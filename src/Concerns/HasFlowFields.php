<?php

namespace Schtzie\FlowField\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Support\FlowFieldDefinition;

/**
 * Resolves #[FlowField] attributes on an Eloquent model and serves reads
 * through FlowFieldCache, while providing manual calc, flush, bulk-read,
 * and query-scope helpers.
 */
trait HasFlowFields
{
    /** @var array<class-string, array<string, FlowFieldDefinition>> */
    protected static array $flowFieldRegistry = [];

    /**
     * Populate the per-class FlowField definition registry when the model boots.
     *
     * @return void
     */
    public static function bootHasFlowFields(): void
    {
        static::resolveFlowFieldDefinitions();
    }

    /**
     * Intercept reads for registered FlowField keys and resolve them via cache;
     * delegate all other keys to Eloquent's standard attribute resolver.
     *
     * @param  mixed  $key
     * @return mixed
     */
    public function getAttribute(mixed $key)
    {
        $definitions = static::$flowFieldRegistry[static::class] ?? static::getFlowFieldDefinitions();

        if (is_string($key) && isset($definitions[$key])) {
            return FlowFieldCache::remember($this, $definitions[$key]->getCacheKeyName(), $definitions[$key]);
        }

        return parent::getAttribute($key);
    }

    /**
     * Recalculate and store the given FlowFields (or all declared fields when omitted).
     *
     * Coalesces compatible aggregates sharing the same relation and where filters into single queries.
     *
     * @param  string  ...$fields
     * @return static
     */
    public function calcFlowFields(string ...$fields): static
    {
        $definitions = static::$flowFieldRegistry[static::class] ?? static::getFlowFieldDefinitions();
        $selected = [];

        foreach ($this->resolveFieldList($definitions, $fields) as $field) {
            if (isset($definitions[$field]) && FlowFieldCache::resolveTtl($definitions[$field]->ttl) !== 0) {
                $selected[$field] = $definitions[$field];
            }
        }

        if (empty($selected)) {
            return $this;
        }

        $values = FlowFieldCalculator::calculateMany($this, $selected);

        foreach ($selected as $field => $definition) {
            FlowFieldCache::put($this, $definition->getCacheKeyName(), $values[$field], $definition->ttl);
        }

        return $this;
    }

    /**
     * Invalidate cached values for the given FlowFields (or all declared fields when omitted).
     *
     * @param  string  ...$fields
     * @return static
     */
    public function flushFlowFields(string ...$fields): static
    {
        $definitions = static::getFlowFieldDefinitions();

        foreach ($this->resolveFieldList($definitions, $fields) as $field) {
            if (isset($definitions[$field])) {
                FlowFieldCache::invalidate(
                    static::class,
                    $this->getKey(),
                    $definitions[$field]->getCacheKeyName(),
                    $this->getConnectionName() ?? config('database.default', 'default'),
                );
            }
        }

        return $this;
    }

    /**
     * Return all or specified FlowField values as an associative array using normal cache lookup semantics.
     *
     * @param  string  ...$fields
     * @return array<string, mixed>
     */
    public function getFlowFieldValues(string ...$fields): array
    {
        $definitions = static::getFlowFieldDefinitions();
        $values = [];

        foreach ($this->resolveFieldList($definitions, $fields) as $field) {
            if (isset($definitions[$field])) {
                $values[$field] = $this->getAttribute($field);
            }
        }

        return $values;
    }

    /**
     * Return all FlowFieldDefinition instances declared on this model class, keyed by snake_case name.
     *
     * @return array<string, FlowFieldDefinition>
     */
    public static function getFlowFieldDefinitions(): array
    {
        static::resolveFlowFieldDefinitions();

        return static::$flowFieldRegistry[static::class] ?? [];
    }

    /**
     * Eagerly calculate and cache FlowFields for every model returned by this query.
     *
     * Uses Builder::afterQuery() on Laravel 11+ and a single guarded retrieved listener on Laravel 10.
     *
     * @param  Builder<static>  $query
     * @param  string  ...$fields
     * @return Builder<static>
     */
    public function scopeWithFlowFields(Builder $query, string ...$fields): Builder
    {
        return $this->registerFlowFieldEagerWarm($query, $fields, false);
    }

    /**
     * Eagerly calculate and cache only missing FlowFields for every model returned by this query.
     *
     * @param  Builder<static>  $query
     * @param  string  ...$fields
     * @return Builder<static>
     */
    public function scopeWithFlowFieldsIfMissing(Builder $query, string ...$fields): Builder
    {
        return $this->registerFlowFieldEagerWarm($query, $fields, true);
    }

    /**
     * Attach eager batch warming via Builder::afterQuery() on Laravel 11+ or retrieved fallback on Laravel 10.
     *
     * @param  Builder<static>  $query
     * @param  array<int, string>  $fields
     * @param  bool  $onlyMissing
     * @return Builder<static>
     */
    protected function registerFlowFieldEagerWarm(Builder $query, array $fields, bool $onlyMissing): Builder
    {
        if (method_exists($query, 'afterQuery')) {
            $query->afterQuery(function (iterable $models) use ($fields, $onlyMissing): void {
                FlowFieldCache::warmBatch($models, empty($fields) ? null : $fields, $onlyMissing);
            });

            return $query;
        }

        $this->registerRetrievedFallback($query->getModel()::class, $fields, $onlyMissing);

        return $query;
    }

    /**
     * Register a single retrieved listener per dispatcher and model class for Laravel 10,
     * where Builder::afterQuery() is unavailable.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, string>  $fields
     * @param  bool  $onlyMissing
     * @return void
     */
    protected function registerRetrievedFallback(string $modelClass, array $fields, bool $onlyMissing = false): void
    {
        $dispatcher = $modelClass::getEventDispatcher();

        if ($dispatcher === null) {
            return;
        }

        $shouldRegister = FlowFieldCache::recordRetrievedFallback($dispatcher, $modelClass, $fields, $onlyMissing);

        if ($shouldRegister) {
            $modelClass::retrieved(function (Model $model) use ($modelClass, $dispatcher): void {
                if ($model::class !== $modelClass) {
                    return;
                }

                $pending = FlowFieldCache::getPendingRetrievedFallback($dispatcher, $modelClass);

                if ($pending === null) {
                    return;
                }

                if ($pending['onlyMissing']) {
                    FlowFieldCache::warmBatch(
                        [$model],
                        empty($pending['fields']) ? null : $pending['fields'],
                        true,
                    );

                    return;
                }

                $model->calcFlowFields(...$pending['fields']);
            });
        }
    }

    /**
     * Order query results by a FlowField aggregate or lookup using a correlated subquery.
     *
     * Supports HasOneOrMany (including MorphOneOrMany and self-referencing relations),
     * BelongsToMany, HasManyThrough, and HasOneThrough. Leaves the query unchanged
     * when the field name is unknown.
     *
     * Note: lookup ordering runs an ORDER BY ... LIMIT 1 subquery per parent row; add
     * a composite index covering (foreign_key, order_column, primary_key) on large tables.
     *
     * @param  Builder<static>  $query
     * @param  string  $field
     * @param  string  $direction
     * @param  ?string  $orderByStrategy
     * @return Builder<static>
     */
    public function scopeOrderByFlowField(
        Builder $query,
        string $field,
        string $direction = 'asc',
        ?string $orderByStrategy = null,
    ): Builder {
        if ($orderByStrategy !== null) {
            $this->assertValidOrderByStrategy($orderByStrategy);
        }

        $direction = $this->assertValidOrderByDirection($direction);

        $definitions = static::getFlowFieldDefinitions();

        if (! isset($definitions[$field])) {
            return $query;
        }

        $definition = $definitions[$field];
        $explicitStrategy = $orderByStrategy ?? $definition->orderByStrategy;
        $strategy = $explicitStrategy ?? (config('flowfield.order_by_strategy') ?? 'subquery');

        if (! is_string($strategy)) {
            throw new InvalidArgumentException("Invalid FlowField orderByStrategy. Expected 'subquery' or 'join'.");
        }

        $this->assertValidOrderByStrategy($strategy);
        $isExplicitJoin = $explicitStrategy === 'join';

        $parent = new static;
        $relation = Relation::noConstraints(fn () => $parent->{$definition->relation}());

        $isJoinSupportedRelation = $relation instanceof HasOneOrMany
            || $relation instanceof BelongsToMany
            || $relation instanceof HasManyThrough
            || $relation instanceof HasOneThrough;

        if ($strategy === 'join' && $isJoinSupportedRelation) {
            if ($this->canUseJoinOrderBy($definition)) {
                return $this->applyJoinOrderBy($query, $parent, $relation, $definition, $direction);
            }

            if ($isExplicitJoin) {
                throw new InvalidArgumentException(
                    "FlowField orderByStrategy 'join' is not supported for method '{$definition->method}' or ofMany lookups on field '{$field}'."
                );
            }
        }

        if ($relation instanceof HasOneOrMany) {
            $related = $relation->getRelated();
            $relatedTable = $related->getTable();
            $parentTable = $parent->getTable();
            $foreignKey = $relation->getForeignKeyName();
            $localKey = $relation->getLocalKeyName();
            $subQuery = $relation->getQuery();

            if ($relatedTable === $parentTable) {
                $subTable = 'ff_'.$relatedTable;
                $subQuery->from("{$relatedTable} as {$subTable}");
                $subQuery->whereColumn("{$subTable}.{$foreignKey}", "{$parentTable}.{$localKey}");
                $morphPrefix = "{$subTable}.";
            } else {
                $subTable = $relatedTable;
                $subQuery->whereColumn("{$relatedTable}.{$foreignKey}", "{$parentTable}.{$localKey}");
                $morphPrefix = '';
            }

            // Constrain morph type so aggregates stay isolated per parent model class.
            if ($relation instanceof MorphOneOrMany) {
                $subQuery->where($morphPrefix.$relation->getMorphType(), $relation->getMorphClass());
            }
        } elseif ($relation instanceof BelongsToMany || $relation instanceof HasManyThrough || $relation instanceof HasOneThrough) {
            $relationQuery = $relation->getQuery();
            $removedScopes = $relationQuery->removedScopes();
            $relatedQuery = $relation->getRelated()->newQuery();

            if (! empty($removedScopes)) {
                $relatedQuery->withoutGlobalScopes($removedScopes);
            }

            $subQuery = $relation->getRelationExistenceQuery($relatedQuery, $query);
            $subQuery->getQuery()->columns = null;
            $from = $subQuery->getQuery()->from;
            $aliasParts = is_string($from) && stripos($from, ' as ') !== false
                ? preg_split('/\s+as\s+/i', $from)
                : false;
            $subTable = is_array($aliasParts) && isset($aliasParts[1])
                ? trim($aliasParts[1])
                : $relation->getRelated()->getTable();

            $baseQuery = $relationQuery->getQuery();
            if (! empty($baseQuery->wheres)) {
                $subQuery->getQuery()->wheres = array_merge($subQuery->getQuery()->wheres, $baseQuery->wheres);
                $subQuery->getQuery()->addBinding($baseQuery->getRawBindings()['where'] ?? [], 'where');
            }
        } else {
            throw new InvalidArgumentException(
                "FlowField 'orderByFlowField' requires a HasOneOrMany, BelongsToMany, HasManyThrough, or HasOneThrough relation. "
                .'Got: '.$relation::class.'.'
            );
        }

        $this->applyOrderBySubquerySelect($subQuery, $definition, $subTable, $relation->getRelated()->getKeyName());
        $definition->applyWhere($subQuery);

        return $query->orderBy($subQuery, $direction);
    }

    /**
     * Validate and normalize an orderByFlowField() sort direction ('asc' or 'desc').
     *
     * @param  string  $direction
     * @return string
     */
    protected function assertValidOrderByDirection(string $direction): string
    {
        $normalized = strtolower($direction);

        if (! in_array($normalized, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException(
                "Invalid FlowField order direction '{$direction}'. Expected 'asc' or 'desc'."
            );
        }

        return $normalized;
    }

    /**
     * Validate that an orderByFlowField() strategy is either 'subquery' or 'join'.
     *
     * @param  string  $strategy
     * @return void
     */
    protected function assertValidOrderByStrategy(string $strategy): void
    {
        if (! in_array($strategy, FlowFieldDefinition::ORDER_BY_STRATEGIES, true)) {
            throw new InvalidArgumentException(
                "Invalid FlowField orderByStrategy '{$strategy}'. Expected 'subquery' or 'join'."
            );
        }
    }

    /**
     * Check whether a FlowFieldDefinition can be sorted with the derived-table LEFT JOIN strategy.
     *
     * @param  FlowFieldDefinition  $definition
     * @return bool
     */
    protected function canUseJoinOrderBy(FlowFieldDefinition $definition): bool
    {
        if ($definition->method === 'lookup' || $definition->ofMany !== null) {
            return false;
        }

        return in_array($definition->method, ['sum', 'count', 'avg', 'average', 'min', 'max', 'exists', 'doesnt_exist'], true);
    }

    /**
     * Sort query results using a derived-table LEFT JOIN with GROUP BY instead of a correlated subquery.
     *
     * @param  Builder<static>  $query
     * @param  Model  $parent
     * @param  Relation<*, *, *>  $relation
     * @param  FlowFieldDefinition  $definition
     * @param  string  $direction
     * @return Builder<static>
     */
    protected function applyJoinOrderBy(
        Builder $query,
        Model $parent,
        Relation $relation,
        FlowFieldDefinition $definition,
        string $direction,
    ): Builder {
        $meta = FlowFieldCalculator::resolveBatchRelationMeta($relation);

        if ($meta === null) {
            throw new InvalidArgumentException(
                "FlowField orderByStrategy 'join' is not supported for ".$relation::class." relations ('{$definition->name}')."
            );
        }

        [$localKey, $groupKey, $aggQuery] = $meta;
        $relatedTable = $relation->getRelated()->getTable();
        $parentTable = $parent->getTable();
        $grammar = $aggQuery->getQuery()->getGrammar();

        $definition->applyWhere($aggQuery);

        $expr = FlowFieldCalculator::buildAggregateFragment($definition, $grammar, $relatedTable, true);
        $aggSub = $aggQuery->toBase()
            ->select([])
            ->selectRaw($grammar->wrap($groupKey)." as __ff_fk, {$expr} as __ff_val")
            ->groupBy($groupKey);

        $joinAlias = '__ff_agg';
        $dir = $this->assertValidOrderByDirection($direction);

        if ($query->getQuery()->columns === null) {
            $query->select("{$parentTable}.*");
        }

        $query->leftJoinSub($aggSub, $joinAlias, function ($join) use ($joinAlias, $parentTable, $localKey): void {
            $join->on("{$joinAlias}.__ff_fk", '=', "{$parentTable}.{$localKey}");
        });

        $orderExpr = match (true) {
            $definition->method === 'doesnt_exist' => "COALESCE({$joinAlias}.__ff_val, 1) {$dir}",
            in_array($definition->method, ['sum', 'count', 'exists'], true) => "COALESCE({$joinAlias}.__ff_val, 0) {$dir}",
            default => "{$joinAlias}.__ff_val {$dir}",
        };

        return $query->orderByRaw($orderExpr);
    }

    /**
     * Configure the SELECT (and LIMIT/ORDER BY for lookups) on a correlated orderByFlowField subquery.
     *
     * @param  Builder<Model>  $subQuery
     * @param  FlowFieldDefinition  $definition
     * @param  string  $subTable
     * @param  string  $keyName
     * @return void
     */
    protected function applyOrderBySubquerySelect(
        Builder $subQuery,
        FlowFieldDefinition $definition,
        string $subTable,
        string $keyName,
    ): void {
        if ($definition->method === 'lookup') {
            if ($definition->column === '*') {
                throw new InvalidArgumentException("FlowField 'lookup' orderByFlowField requires a specific column name.");
            }

            FlowFieldCalculator::assertValidColumnIdentifier($definition->column);
            $subQuery->select(FlowFieldCalculator::qualifyColumn($definition->column, $subTable))->limit(1);

            if ($definition->ofMany !== null) {
                $columns = FlowFieldCalculator::resolveOfManyColumns($definition->ofMany, $definition->column, $keyName);

                foreach ($columns as $orderCol => $agg) {
                    FlowFieldCalculator::assertValidColumnIdentifier($orderCol);
                    $subQuery->orderBy(
                        FlowFieldCalculator::qualifyColumn($orderCol, $subTable),
                        $agg === 'MAX' ? 'desc' : 'asc',
                    );
                }
            }

            return;
        }

        $subQuery->selectRaw(
            FlowFieldCalculator::buildAggregateFragment($definition, $subQuery->getQuery()->getGrammar(), $subTable, true)
        );
    }

    /**
     * Default an empty field list to all FlowField names defined on the model.
     *
     * @param  array<string, FlowFieldDefinition>  $definitions
     * @param  array<int, string>  $fields
     * @return array<int, string>
     */
    private function resolveFieldList(array $definitions, array $fields): array
    {
        return empty($fields) ? array_keys($definitions) : $fields;
    }

    /**
     * Reflect public and protected methods once per model class to cache #[FlowField] definitions.
     *
     * @return void
     */
    protected static function resolveFlowFieldDefinitions(): void
    {
        if (isset(static::$flowFieldRegistry[static::class])) {
            return;
        }

        static::$flowFieldRegistry[static::class] = [];

        $reflection = new ReflectionClass(static::class);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PROTECTED | ReflectionMethod::IS_PUBLIC) as $method) {
            $attribute = $method->getAttributes(FlowField::class)[0] ?? null;

            if ($attribute !== null) {
                $snakeName = Str::snake($method->getName());

                static::$flowFieldRegistry[static::class][$snakeName] = FlowFieldDefinition::fromAttribute(
                    $snakeName,
                    $attribute->newInstance(),
                );
            }
        }
    }
}
