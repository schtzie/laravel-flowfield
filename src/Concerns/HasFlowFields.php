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
use WeakMap;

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
     * Tracks pending withFlowFields() fallback registrations per event dispatcher
     * so Laravel 10 does not stack listeners or skip fresh dispatchers across tests.
     *
     * @var WeakMap<object, array<class-string, array<int, string>>>|null
     */
    protected static ?WeakMap $retrievedFallbackState = null;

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
            if (isset($definitions[$field])) {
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
        if (method_exists($query, 'afterQuery')) {
            $query->afterQuery(function (iterable $models) use ($fields): void {
                FlowFieldCache::warmBatch($models, empty($fields) ? null : $fields);
            });

            return $query;
        }

        $this->registerRetrievedFallback($query->getModel()::class, $fields);

        return $query;
    }

    /**
     * Register a single retrieved listener per dispatcher and model class for Laravel 10,
     * where Builder::afterQuery() is unavailable.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, string>  $fields
     * @return void
     */
    protected function registerRetrievedFallback(string $modelClass, array $fields): void
    {
        $dispatcher = $modelClass::getEventDispatcher();

        if ($dispatcher === null) {
            return;
        }

        static::$retrievedFallbackState ??= new WeakMap;
        $state = static::$retrievedFallbackState[$dispatcher] ?? [];
        $alreadyRegistered = array_key_exists($modelClass, $state);
        $state[$modelClass] = $fields;
        static::$retrievedFallbackState[$dispatcher] = $state;

        if (! $alreadyRegistered) {
            $modelClass::retrieved(function (Model $model) use ($modelClass, $dispatcher): void {
                if ($model::class !== $modelClass) {
                    return;
                }

                $pending = static::$retrievedFallbackState[$dispatcher][$modelClass] ?? null;

                if ($pending !== null) {
                    $model->calcFlowFields(...$pending);
                }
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
     * @return Builder<static>
     */
    public function scopeOrderByFlowField(Builder $query, string $field, string $direction = 'asc'): Builder
    {
        $definitions = static::getFlowFieldDefinitions();

        if (! isset($definitions[$field])) {
            return $query;
        }

        $definition = $definitions[$field];
        $parent = new static;
        $relation = Relation::noConstraints(fn () => $parent->{$definition->relation}());

        if ($relation instanceof HasOneOrMany) {
            $strategy = config('flowfield.order_by_strategy', 'subquery');

            if ($strategy === 'join' && $this->canUseJoinOrderBy($definition)) {
                return $this->applyJoinOrderBy($query, $parent, $relation, $definition, $direction);
            }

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
            $subTable = is_string($from) && stripos($from, ' as ') !== false
                ? trim(preg_split('/\s+as\s+/i', $from)[1])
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
     * @param  HasOneOrMany<*, *, *>  $relation
     * @param  FlowFieldDefinition  $definition
     * @param  string  $direction
     * @return Builder<static>
     */
    protected function applyJoinOrderBy(
        Builder $query,
        Model $parent,
        HasOneOrMany $relation,
        FlowFieldDefinition $definition,
        string $direction,
    ): Builder {
        $relatedTable = $relation->getRelated()->getTable();
        $parentTable = $parent->getTable();
        $foreignKey = $relation->getForeignKeyName();
        $localKey = $relation->getLocalKeyName();
        $qualifiedFk = str_contains($foreignKey, '.') ? $foreignKey : "{$relatedTable}.{$foreignKey}";

        $aggQuery = $relation->getQuery();
        $grammar = $aggQuery->getQuery()->getGrammar();

        if ($relation instanceof MorphOneOrMany) {
            $morphType = $relation->getMorphType();
            $qualifiedMorph = str_contains($morphType, '.') ? $morphType : "{$relatedTable}.{$morphType}";
            $aggQuery->where($qualifiedMorph, $relation->getMorphClass());
        }

        $definition->applyWhere($aggQuery);

        $expr = $this->buildAggregateExpression($definition, $aggQuery, $relatedTable);
        $aggSub = $aggQuery->toBase()
            ->selectRaw($grammar->wrap($qualifiedFk)." as __ff_fk, {$expr} as __ff_val")
            ->groupBy($qualifiedFk);

        $joinAlias = '__ff_agg';
        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';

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

            $this->assertValidColumnIdentifier($definition->column);
            $qualifiedColumn = str_contains($definition->column, '.')
                ? $definition->column
                : "{$subTable}.{$definition->column}";

            $subQuery->select($qualifiedColumn)->limit(1);

            if ($definition->ofMany !== null) {
                $columns = FlowFieldCalculator::resolveOfManyColumns($definition->ofMany, $definition->column, $keyName);

                foreach ($columns as $orderCol => $agg) {
                    $this->assertValidColumnIdentifier($orderCol);
                    $qualifiedOrder = str_contains($orderCol, '.') ? $orderCol : "{$subTable}.{$orderCol}";
                    $subQuery->orderBy($qualifiedOrder, $agg === 'MAX' ? 'desc' : 'asc');
                }
            }

            return;
        }

        $subQuery->selectRaw($this->buildAggregateExpression($definition, $subQuery, $subTable));
    }

    /**
     * Validate a FlowField column identifier to prevent SQL injection in raw expressions.
     *
     * @param  string  $column
     * @return void
     */
    protected function assertValidColumnIdentifier(string $column): void
    {
        if (! preg_match('/^(\*|[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?)$/', $column)) {
            throw new InvalidArgumentException("Invalid FlowField column identifier: {$column}");
        }
    }

    /**
     * Build the SQL aggregate expression for a correlated orderByFlowField subquery
     * after validating and grammar-wrapping the column identifier.
     *
     * @param  FlowFieldDefinition  $definition
     * @param  Builder<Model>  $subQuery
     * @param  ?string  $tablePrefix
     * @return string
     */
    protected function buildAggregateExpression(
        FlowFieldDefinition $definition,
        Builder $subQuery,
        ?string $tablePrefix = null,
    ): string {
        $this->assertValidColumnIdentifier($definition->column);

        $rawColumn = $definition->column;

        if ($rawColumn !== '*' && $tablePrefix !== null && ! str_contains($rawColumn, '.')) {
            $rawColumn = "{$tablePrefix}.{$rawColumn}";
        }

        $column = $rawColumn === '*'
            ? '*'
            : $subQuery->getQuery()->getGrammar()->wrap($rawColumn);

        return match ($definition->method) {
            'sum' => $definition->distinct && $definition->column !== '*'
                ? "COALESCE(SUM(DISTINCT {$column}), 0)"
                : "COALESCE(SUM({$column}), 0)",
            'count' => $definition->distinct
                ? "COUNT(DISTINCT {$column})"
                : "COUNT({$column})",
            'avg', 'average' => $definition->distinct && $definition->column !== '*'
                ? "AVG(DISTINCT {$column})"
                : "AVG({$column})",
            'min' => "MIN({$column})",
            'max' => "MAX({$column})",
            'exists' => 'CASE WHEN COUNT(*) > 0 THEN 1 ELSE 0 END',
            'doesnt_exist' => 'CASE WHEN COUNT(*) = 0 THEN 1 ELSE 0 END',
            default => throw new InvalidArgumentException("Unsupported FlowField method: {$definition->method}"),
        };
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
