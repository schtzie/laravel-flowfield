<?php

namespace Schtzie\FlowField\Concerns;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Support\FlowFieldBatch;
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
     * Populate the per-class FlowField definition registry when the model boots
     * and register lightweight self-invalidation for BelongsTo/MorphTo FlowFields.
     *
     * @return void
     */
    public static function bootHasFlowFields(): void
    {
        static::resolveFlowFieldDefinitions();

        static::updated(static function (Model $model): void {
            $model->invalidateLocalRelationFlowFieldsOnUpdate();
        });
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
        $this->requireFlowFieldKey();

        $definitions = static::$flowFieldRegistry[static::class] ?? static::getFlowFieldDefinitions();
        $selected = [];

        foreach ($this->resolveFieldList($definitions, $fields) as $field) {
            if (isset($definitions[$field]) && FlowFieldCache::resolveTtl($definitions[$field]->ttl) !== 0) {
                $selected[] = $field;
            }
        }

        if (empty($selected)) {
            return $this;
        }

        FlowFieldCache::warm($this, $selected);

        return $this;
    }

    /**
     * Invalidate cached values for the given FlowFields (or all declared fields in O(1) when omitted).
     *
     * @param  string  ...$fields
     * @return static
     */
    public function flushFlowFields(string ...$fields): static
    {
        $key = $this->requireFlowFieldKey();
        $connection = $this->getConnectionName() ?? config('database.default', 'default');
        $connectionName = is_string($connection) ? $connection : null;

        if ($fields === []) {
            FlowFieldCache::invalidateAll(static::class, $key, $connectionName);

            return $this;
        }

        $definitions = static::getFlowFieldDefinitions();
        FlowFieldCache::resetLastOperationFailure();

        foreach ($fields as $field) {
            if (isset($definitions[$field])) {
                FlowFieldCache::invalidate(
                    static::class,
                    $key,
                    $definitions[$field]->getCacheKeyName(),
                    $connectionName,
                );

                if (FlowFieldCache::lastOperationFailed()) {
                    break;
                }
            }
        }

        return $this;
    }

    /**
     * Return all or specified FlowField values as an associative array using batched cache lookup.
     *
     * @param  string  ...$fields
     * @return array<string, mixed>
     */
    public function getFlowFieldValues(string ...$fields): array
    {
        $definitions = static::getFlowFieldDefinitions();
        $selected = [];

        foreach ($this->resolveFieldList($definitions, $fields) as $field) {
            if (isset($definitions[$field])) {
                $selected[$field] = $definitions[$field];
            }
        }

        if ($selected === []) {
            return [];
        }

        return FlowFieldCache::rememberMany($this, $selected);
    }

    /**
     * Ensure the model has a persisted int|string primary key before cache/SQL operations.
     *
     * @return int|string
     */
    private function requireFlowFieldKey(): int|string
    {
        $key = $this->getKey();

        if (! is_int($key) && ! is_string($key)) {
            throw new InvalidArgumentException(
                'FlowField cache requires a persisted model with a non-null int|string primary key for '.static::class.'.'
            );
        }

        return $key;
    }

    /**
     * Invalidate local BelongsTo/MorphTo FlowFields on this model when its own FK or morph-type column changes.
     *
     * @return void
     */
    protected function invalidateLocalRelationFlowFieldsOnUpdate(): void
    {
        $changes = $this->getChanges();

        if ($changes === []) {
            return;
        }

        $key = $this->getKey();

        if (! is_int($key) && ! is_string($key)) {
            return;
        }

        $pointers = FlowFieldCache::memoizeLocalRelationPointers(static::class, static function (): array {
            $definitions = static::$flowFieldRegistry[static::class] ?? static::getFlowFieldDefinitions();
            $probe = new (static::class);
            $resolved = [];

            foreach ($definitions as $definition) {
                if (! method_exists($probe, $definition->relation)) {
                    continue;
                }

                // Probe on an empty instance so invalid/deleted MorphTo targets on $this never fatal.
                $relation = Relation::noConstraints(static fn () => $probe->{$definition->relation}());

                if (! $relation instanceof BelongsTo) {
                    continue;
                }

                $resolved[] = [
                    'cacheKey' => $definition->getCacheKeyName(),
                    'fk' => $relation->getForeignKeyName(),
                    'morphType' => $relation instanceof MorphTo ? $relation->getMorphType() : null,
                    'ttl' => $definition->ttl,
                ];
            }

            return $resolved;
        });

        $affectedKeys = [];

        foreach ($pointers as $pointer) {
            if (FlowFieldCache::resolveTtl($pointer['ttl']) === 0) {
                continue;
            }

            $fkChanged = $this->wasChanged($pointer['fk']);
            $typeChanged = $pointer['morphType'] !== null && $this->wasChanged($pointer['morphType']);

            if ($fkChanged || $typeChanged) {
                $affectedKeys[] = $pointer['cacheKey'];
            }
        }

        if ($affectedKeys === []) {
            return;
        }

        $connectionName = $this->getConnectionName() ?? config('database.default', 'default');
        $connStr = is_string($connectionName) ? $connectionName : null;
        $modelClass = static::class;

        if (FlowFieldBatch::isActive()) {
            FlowFieldBatch::record($modelClass, $key, $connStr, $this->getConnection(), propagate: false);

            return;
        }

        $this->getConnection()->afterCommit(static function () use ($modelClass, $key, $affectedKeys, $connStr): void {
            FlowFieldCache::resetLastOperationFailure();

            foreach ($affectedKeys as $cacheKeyName) {
                FlowFieldCache::invalidate($modelClass, $key, $cacheKeyName, $connStr);

                if (FlowFieldCache::lastOperationFailed()) {
                    break;
                }
            }
        });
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

        $parent = $query->getModel();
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

        $isSelfReferencing = false;

        if ($relation instanceof HasOneOrMany) {
            $related = $relation->getRelated();
            $relatedTable = $related->getTable();
            $parentTable = $parent->getTable();
            $foreignKey = $relation->getForeignKeyName();
            $localKey = $relation->getLocalKeyName();
            $subQuery = $relation->getQuery();

            if ($relatedTable === $parentTable) {
                $isSelfReferencing = true;
                $subTable = 'ff_'.$relatedTable;
                $this->rewriteWheresForAlias($subQuery->getQuery()->wheres, $relatedTable, $subTable);

                if (in_array(SoftDeletes::class, class_uses_recursive($related), true)
                    && ! in_array(SoftDeletingScope::class, $subQuery->removedScopes(), true)
                ) {
                    $subQuery->withoutGlobalScope(SoftDeletingScope::class);
                    $subQuery->whereNull($this->rewriteColumnForAlias($related->getDeletedAtColumn(), $relatedTable, $subTable));
                }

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

        if ($isSelfReferencing && ! empty($definition->where)) {
            $qualifiedWhere = $this->qualifyWhereKeysForAlias($definition->where, $relation->getRelated()->getTable(), $subTable);
            $aliasedDef = new FlowFieldDefinition(
                name: $definition->name,
                method: $definition->method,
                relation: $definition->relation,
                column: $definition->column,
                where: $qualifiedWhere,
                ttl: $definition->ttl,
                cacheKey: $definition->cacheKey,
                distinct: $definition->distinct,
                ofMany: $definition->ofMany,
                orderByStrategy: $definition->orderByStrategy,
            );
            $aliasedDef->applyWhere($subQuery);
        } else {
            $definition->applyWhere($subQuery);
        }

        return $query->orderBy($subQuery, $direction);
    }

    /**
     * Rewrite table-qualified or bare column references in existing where clauses
     * to target the aliased table in self-referencing subqueries.
     *
     * @param  array<int, array<string, mixed>>  $wheres
     * @param  string  $relatedTable
     * @param  string  $subTable
     * @return void
     */
    private function rewriteWheresForAlias(array &$wheres, string $relatedTable, string $subTable): void
    {
        foreach ($wheres as &$where) {
            $type = $where['type'] ?? null;

            if ($type === 'Nested' && isset($where['query']) && is_object($where['query']) && property_exists($where['query'], 'wheres') && is_array($where['query']->wheres)) {
                $this->rewriteWheresForAlias($where['query']->wheres, $relatedTable, $subTable);

                continue;
            }

            if ($type === 'Column') {
                if (isset($where['first']) && is_string($where['first'])) {
                    $where['first'] = $this->rewriteColumnForAlias($where['first'], $relatedTable, $subTable);
                }

                if (isset($where['second']) && is_string($where['second'])) {
                    $where['second'] = $this->rewriteColumnForAlias($where['second'], $relatedTable, $subTable);
                }

                continue;
            }

            if (isset($where['column']) && is_string($where['column'])) {
                $where['column'] = $this->rewriteColumnForAlias($where['column'], $relatedTable, $subTable);
            }
        }
        unset($where);
    }

    /**
     * Qualify a where array's keys against $subTable, handling JSON 'col->path' selectors.
     *
     * @param  array<string, mixed>  $where
     * @param  string  $relatedTable
     * @param  string  $subTable
     * @return array<string, mixed>
     */
    private function qualifyWhereKeysForAlias(array $where, string $relatedTable, string $subTable): array
    {
        $qualified = [];

        foreach ($where as $column => $value) {
            $key = is_string($column)
                ? $this->rewriteColumnForAlias($column, $relatedTable, $subTable)
                : $column;
            $qualified[$key] = $value;
        }

        return $qualified;
    }

    /**
     * Rewrite a single column or JSON selector to reference the aliased self-join table.
     *
     * @param  string  $column
     * @param  string  $relatedTable
     * @param  string  $subTable
     * @return string
     */
    private function rewriteColumnForAlias(string $column, string $relatedTable, string $subTable): string
    {
        $jsonSuffix = '';
        $baseCol = $column;

        if (str_contains($column, '->')) {
            $arrowPos = strpos($column, '->');
            if ($arrowPos !== false) {
                $baseCol = substr($column, 0, $arrowPos);
                $jsonSuffix = substr($column, $arrowPos);
            }
        }

        $unquotedBase = implode('.', array_map(
            static fn (string $segment): string => trim($segment, '"`[]'),
            explode('.', $baseCol),
        ));
        $unquotedTable = implode('.', array_map(
            static fn (string $segment): string => trim($segment, '"`[]'),
            explode('.', $relatedTable),
        ));

        if (str_starts_with($unquotedBase, $unquotedTable.'.')) {
            return $subTable.'.'.substr($unquotedBase, strlen($unquotedTable) + 1).$jsonSuffix;
        }

        if (str_contains($unquotedBase, '.')) {
            return $column;
        }

        return $subTable.'.'.$unquotedBase.$jsonSuffix;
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
        $aggQuery->reorder();
        FlowFieldCalculator::assertValidIdentifierSegments($groupKey);

        $expr = FlowFieldCalculator::buildAggregateFragment($definition, $grammar, $relatedTable, true);
        $aggSub = $aggQuery->toBase()
            ->select([])
            ->selectRaw($grammar->wrap($groupKey)." as __ff_fk, {$expr} as __ff_val")
            ->groupBy($groupKey);

        $joinAlias = $this->resolveUniqueJoinAlias($query);
        $dir = $this->assertValidOrderByDirection($direction);

        if ($query->getQuery()->columns === null || $query->getQuery()->columns === ['*']) {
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
     * Pick a unique derived-table alias (__ff_agg, __ff_agg_2, ...) that does not
     * collide with existing joins on the query.
     *
     * @param  Builder<static>  $query
     * @return string
     */
    private function resolveUniqueJoinAlias(Builder $query): string
    {
        $existing = [];
        $grammar = $query->getQuery()->getGrammar();

        foreach ($query->getQuery()->joins ?? [] as $join) {
            $table = $join->table instanceof Expression
                ? $join->table->getValue($grammar)
                : $join->table;

            if (! is_string($table)) {
                continue;
            }

            if (preg_match('/\s+as\s+([^\s]+)\s*$/i', $table, $matches) === 1) {
                $existing[strtolower(trim($matches[1], '"`[]'))] = true;
            } else {
                $existing[strtolower(trim($table, '"`[]'))] = true;
            }
        }

        if (! isset($existing['__ff_agg'])) {
            return '__ff_agg';
        }

        $suffix = 2;
        while (isset($existing["__ff_agg_{$suffix}"])) {
            $suffix++;
        }

        return "__ff_agg_{$suffix}";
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
                $subQuery->reorder();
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

        $subQuery->reorder();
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
