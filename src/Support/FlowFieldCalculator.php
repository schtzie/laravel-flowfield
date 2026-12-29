<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Grammar;
use InvalidArgumentException;

/**
 * Executes aggregate, lookup, and inline ofMany queries for a FlowFieldDefinition
 * against a parent Eloquent model's relationship.
 */
class FlowFieldCalculator
{
    private const COLUMN_IDENTIFIER_REGEX = '/^(\*|[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?)$/';

    /**
     * Evaluate a FlowFieldDefinition against the parent model and return its raw query result.
     *
     * @param  Model  $parent
     * @param  FlowFieldDefinition  $definition
     * @return mixed
     */
    public static function calculate(Model $parent, FlowFieldDefinition $definition): mixed
    {
        if ($definition->ofMany !== null) {
            return static::calculateOfMany($parent, $definition);
        }

        $query = static::resolveRelation($parent, $definition->relation);

        if (static::isUnresolvedMorphTo($parent, $query)) {
            return match ($definition->method) {
                'sum', 'count', 'avg', 'average', 'min', 'max', 'exists', 'doesnt_exist', 'lookup' => static::normalizeAggregateValue($definition->method, null),
                default => throw new InvalidArgumentException("Unsupported FlowField method: {$definition->method}"),
            };
        }

        $definition->applyWhere($query);

        return match ($definition->method) {
            'sum' => $definition->distinct && $definition->column !== '*'
                ? $query->distinct()->sum($definition->column)
                : $query->sum($definition->column),
            'count' => $definition->distinct
                ? $query->distinct()->count($definition->column)
                : $query->count($definition->column),
            'avg', 'average' => $definition->distinct && $definition->column !== '*'
                ? $query->distinct()->avg($definition->column)
                : $query->avg($definition->column),
            'min' => $query->min($definition->column),
            'max' => $query->max($definition->column),
            'exists' => $query->exists(),
            'doesnt_exist' => ! $query->exists(),
            // Returns null when no related record matches.
            'lookup' => $query->value($definition->column),
            default => throw new InvalidArgumentException("Unsupported FlowField method: {$definition->method}"),
        };
    }

    /**
     * Compute multiple FlowFieldDefinitions for one parent model, coalescing compatible
     * aggregates that share the same relation and where signature into a single SQL query.
     *
     * @param  Model  $parent
     * @param  array<string, FlowFieldDefinition>  $definitions
     * @return array<string, mixed>
     */
    public static function calculateMany(Model $parent, array $definitions): array
    {
        $results = [];
        [$groups, $singles] = static::groupDefinitions($definitions);

        foreach ($singles as $name => $definition) {
            $results[$name] = static::calculate($parent, $definition);
        }

        foreach ($groups as $group) {
            if (count($group) === 1) {
                $def = $group[0];
                $results[$def->name] = static::calculate($parent, $def);

                continue;
            }

            $first = $group[0];
            $query = static::resolveRelation($parent, $first->relation);

            if (static::isUnresolvedMorphTo($parent, $query)) {
                foreach ($group as $def) {
                    $results[$def->name] = static::normalizeAggregateValue($def->method, null);
                }

                continue;
            }

            $first->applyWhere($query);
            $grammar = $query->getQuery()->getGrammar();

            $selects = [];
            foreach ($group as $idx => $def) {
                $alias = "__ff_{$idx}";
                $selects[] = static::buildAggregateFragment($def, $grammar)." as {$alias}";
            }

            $row = $query->toBase()->select([])->selectRaw(implode(', ', $selects))->first();

            foreach ($group as $idx => $def) {
                $alias = "__ff_{$idx}";
                $raw = $row?->{$alias};
                $results[$def->name] = static::normalizeAggregateValue($def->method, $raw);
            }
        }

        return $results;
    }

    /**
     * Compute FlowFieldDefinitions across a batch of same-class parent models using
     * grouped WHERE key IN (...) GROUP BY key queries for compatible HasOneOrMany,
     * MorphOneOrMany, BelongsToMany (including MorphToMany/MorphedByMany),
     * HasManyThrough, and HasOneThrough aggregates.
     *
     * @param  array<int, Model>  $models
     * @param  array<string, FlowFieldDefinition>  $definitions
     * @return array<string, array<string, mixed>>
     */
    public static function calculateBatch(array $models, array $definitions): array
    {
        $results = [];
        $ids = [];

        foreach ($models as $model) {
            $key = $model->getKey();
            if (is_int($key) || is_string($key)) {
                $results[(string) $key] = [];
                $ids[] = $key;
            }
        }

        if (empty($ids) || empty($definitions)) {
            return $results;
        }

        $sample = $models[0];
        [$groups, $fallbacks] = static::groupDefinitions($definitions);

        foreach ($groups as $group) {
            $first = $group[0];
            $relation = Relation::noConstraints(fn () => static::resolveRelation($sample, $first->relation));

            if ($relation instanceof MorphTo) {
                static::calculateMorphToBatchGroup($models, $relation, $group, $results);

                continue;
            }

            $meta = static::resolveBatchRelationMeta($relation);

            if ($meta === null) {
                foreach ($group as $def) {
                    $fallbacks[$def->name] = $def;
                }

                continue;
            }

            [$localKey, $groupKey, $query] = $meta;
            $parentKeys = [];
            $localToPrimary = [];

            foreach ($models as $model) {
                $lk = $model->getAttribute($localKey);
                $pk = $model->getKey();

                if (! is_int($pk) && ! is_string($pk)) {
                    continue;
                }

                if (is_int($lk) || is_string($lk)) {
                    $parentKeys[] = $lk;
                    $localToPrimary[(string) $lk][] = (string) $pk;
                } else {
                    foreach ($group as $def) {
                        $results[(string) $pk][$def->name] = static::normalizeAggregateValue($def->method, null);
                    }
                }
            }

            $parentKeys = array_values(array_unique($parentKeys, SORT_REGULAR));

            if (empty($parentKeys)) {
                continue;
            }

            $grammar = $query->getQuery()->getGrammar();

            $query->whereIn($groupKey, $parentKeys);
            $first->applyWhere($query);

            $selects = [$grammar->wrap($groupKey).' as __ff_fk'];
            foreach ($group as $idx => $def) {
                $selects[] = static::buildAggregateFragment($def, $grammar)." as __ff_{$idx}";
            }

            $rows = $query->toBase()->select([])->selectRaw(implode(', ', $selects))->groupBy($groupKey)->get();
            $mapped = [];

            foreach ($rows as $row) {
                $fk = $row->__ff_fk;
                if (is_int($fk) || is_string($fk)) {
                    $mapped[(string) $fk] = $row;
                }
            }

            foreach ($localToPrimary as $lkStr => $primaryKeys) {
                $row = $mapped[$lkStr] ?? null;

                foreach ($primaryKeys as $pkStr) {
                    foreach ($group as $idx => $def) {
                        $alias = "__ff_{$idx}";
                        $raw = $row !== null ? $row->{$alias} : null;
                        $results[$pkStr][$def->name] = static::normalizeAggregateValue($def->method, $raw);
                    }
                }
            }
        }

        if (! empty($fallbacks)) {
            foreach ($models as $model) {
                $pk = $model->getKey();
                if (! is_int($pk) && ! is_string($pk)) {
                    continue;
                }

                $computed = static::calculateMany($model, $fallbacks);
                foreach ($computed as $name => $value) {
                    $results[(string) $pk][$name] = $value;
                }
            }
        }

        return $results;
    }

    /**
     * Batch a coalescible MorphTo aggregate group with one grouped query per distinct resolved morph type.
     *
     * Unresolved rows (null/empty morph type, null foreign key, or unresolvable type) receive
     * normalized empty values without executing SQL.
     *
     * @param  array<int, Model>  $models
     * @param  MorphTo<*, *>  $sampleRelation
     * @param  array<int, FlowFieldDefinition>  $group
     * @param  array<string, array<string, mixed>>  $results
     * @return void
     */
    protected static function calculateMorphToBatchGroup(
        array $models,
        MorphTo $sampleRelation,
        array $group,
        array &$results,
    ): void {
        $first = $group[0];
        $morphTypeCol = $sampleRelation->getMorphType();
        $foreignKeyCol = $sampleRelation->getForeignKeyName();
        $partitions = [];

        foreach ($models as $model) {
            $pk = $model->getKey();
            if (! is_int($pk) && ! is_string($pk)) {
                continue;
            }

            $rawType = $model->getAttribute($morphTypeCol);
            $fk = $model->getAttribute($foreignKeyCol);

            if (! is_string($rawType) || $rawType === '' || (! is_int($fk) && ! is_string($fk))) {
                foreach ($group as $def) {
                    $results[(string) $pk][$def->name] = static::normalizeAggregateValue($def->method, null);
                }

                continue;
            }

            $targetClass = Relation::getMorphedModel($rawType) ?? $rawType;

            if (! class_exists($targetClass) || ! is_subclass_of($targetClass, Model::class)) {
                foreach ($group as $def) {
                    $results[(string) $pk][$def->name] = static::normalizeAggregateValue($def->method, null);
                }

                continue;
            }

            $partitions[$targetClass]['sample'] ??= $model;
            $partitions[$targetClass]['ids'][] = $fk;
            $partitions[$targetClass]['map'][(string) $fk][] = (string) $pk;
        }

        foreach ($partitions as $targetClass => $partition) {
            $sample = $partition['sample'];
            $typedRelation = Relation::noConstraints(fn () => static::resolveRelation($sample, $first->relation));
            $targetInstance = new $targetClass;
            $targetTable = $targetInstance->getTable();
            $ownerKey = $typedRelation instanceof MorphTo
                ? ($typedRelation->getOwnerKeyName() ?: $targetInstance->getKeyName())
                : $targetInstance->getKeyName();
            $groupKey = static::qualifyColumn($ownerKey, $targetTable);
            $query = $typedRelation->getQuery();
            $ownerIds = array_values(array_unique($partition['ids'], SORT_REGULAR));

            $grammar = $query->getQuery()->getGrammar();
            $query->whereIn($groupKey, $ownerIds);
            $first->applyWhere($query);

            $selects = [$grammar->wrap($groupKey).' as __ff_fk'];
            foreach ($group as $idx => $def) {
                $selects[] = static::buildAggregateFragment($def, $grammar)." as __ff_{$idx}";
            }

            $rows = $query->toBase()->select([])->selectRaw(implode(', ', $selects))->groupBy($groupKey)->get();
            $mapped = [];

            foreach ($rows as $row) {
                $fk = $row->__ff_fk;
                if (is_int($fk) || is_string($fk)) {
                    $mapped[(string) $fk] = $row;
                }
            }

            foreach ($partition['map'] as $fkStr => $primaryKeys) {
                $row = $mapped[$fkStr] ?? null;

                foreach ($primaryKeys as $pkStr) {
                    foreach ($group as $idx => $def) {
                        $alias = "__ff_{$idx}";
                        $raw = $row !== null ? $row->{$alias} : null;
                        $results[$pkStr][$def->name] = static::normalizeAggregateValue($def->method, $raw);
                    }
                }
            }
        }
    }

    /**
     * Resolve the parent local key, grouped SQL column, and base query for a batch-groupable relation.
     *
     * Returns null for relations that must fall back to per-model calculation.
     *
     * @param  Relation<*, *, *>  $relation
     * @return array{0: string, 1: string, 2: Builder<*>}|null
     */
    public static function resolveBatchRelationMeta(Relation $relation): ?array
    {
        if ($relation instanceof HasOneOrMany) {
            $relatedTable = $relation->getRelated()->getTable();
            $qualifiedFk = static::qualifyColumn($relation->getForeignKeyName(), $relatedTable);
            $query = $relation->getQuery();

            if ($relation instanceof MorphOneOrMany) {
                $qualifiedMorph = static::qualifyColumn($relation->getMorphType(), $relatedTable);
                $query->where($qualifiedMorph, $relation->getMorphClass());
            }

            return [$relation->getLocalKeyName(), $qualifiedFk, $query];
        }

        if ($relation instanceof BelongsTo && ! $relation instanceof MorphTo) {
            $relatedTable = $relation->getRelated()->getTable();
            $qualifiedOwnerKey = static::qualifyColumn($relation->getOwnerKeyName(), $relatedTable);

            return [$relation->getForeignKeyName(), $qualifiedOwnerKey, $relation->getQuery()];
        }

        if ($relation instanceof BelongsToMany) {
            $query = $relation->getQuery();

            // Relation::noConstraints() skips addWhereConstraints(), which carries the morph filter.
            if ($relation instanceof MorphToMany) {
                $query->where($relation->qualifyPivotColumn($relation->getMorphType()), $relation->getMorphClass());
            }

            return [$relation->getParentKeyName(), $relation->getQualifiedForeignPivotKeyName(), $query];
        }

        if ($relation instanceof HasManyThrough || $relation instanceof HasOneThrough) {
            return [$relation->getLocalKeyName(), $relation->getQualifiedFirstKeyName(), $relation->getQuery()];
        }

        return null;
    }

    /**
     * Check whether a MorphTo relation lacks a morph type or key, so no target record can match.
     *
     * Prevents Laravel 10 from compiling an empty owner-key column (`table."" IS NULL`)
     * and avoids executing a doomed SQL query on all Laravel versions.
     *
     * @param  Model  $parent
     * @param  Relation<*, *, *>  $relation
     * @return bool
     */
    protected static function isUnresolvedMorphTo(Model $parent, Relation $relation): bool
    {
        if (! $relation instanceof MorphTo) {
            return false;
        }

        $type = $parent->getAttribute($relation->getMorphType());
        $id = $parent->getAttribute($relation->getForeignKeyName());

        return $type === null || $type === '' || $id === null;
    }

    /**
     * Partition FlowFieldDefinitions into coalescible (relation, where) groups and single-query fallbacks.
     *
     * @param  array<string, FlowFieldDefinition>  $definitions
     * @return array{0: array<string, array<int, FlowFieldDefinition>>, 1: array<string, FlowFieldDefinition>}
     */
    protected static function groupDefinitions(array $definitions): array
    {
        $groups = [];
        $fallbacks = [];

        foreach ($definitions as $name => $definition) {
            if (! static::isCoalescibleAggregate($definition)) {
                $fallbacks[$name] = $definition;

                continue;
            }

            $signature = $definition->relation."\0".serialize($definition->where);
            $groups[$signature][] = $definition;
        }

        return [$groups, $fallbacks];
    }

    /**
     * Check whether a definition can safely be combined into a multi-aggregate SELECT.
     *
     * @param  FlowFieldDefinition  $definition
     * @return bool
     */
    protected static function isCoalescibleAggregate(FlowFieldDefinition $definition): bool
    {
        if ($definition->ofMany !== null) {
            return false;
        }

        if (! in_array($definition->method, ['sum', 'count', 'avg', 'average', 'min', 'max', 'exists', 'doesnt_exist'], true)) {
            return false;
        }

        return (bool) preg_match(self::COLUMN_IDENTIFIER_REGEX, $definition->column);
    }

    /**
     * Validate a FlowField column identifier to prevent SQL injection in raw expressions.
     *
     * @param  string  $column
     * @return void
     */
    public static function assertValidColumnIdentifier(string $column): void
    {
        if (! preg_match(self::COLUMN_IDENTIFIER_REGEX, $column)) {
            throw new InvalidArgumentException("Invalid FlowField column identifier: {$column}");
        }
    }

    /**
     * Prefix an unqualified column name with its table name.
     *
     * @param  string  $column
     * @param  string  $table
     * @return string
     */
    public static function qualifyColumn(string $column, string $table): string
    {
        return str_contains($column, '.') ? $column : "{$table}.{$column}";
    }

    /**
     * Build a grammar-wrapped SQL aggregate fragment for coalesced, batched, or order-by queries.
     *
     * @param  FlowFieldDefinition  $definition
     * @param  Grammar  $grammar
     * @param  ?string  $tablePrefix
     * @param  bool  $coalesceSum
     * @return string
     */
    public static function buildAggregateFragment(
        FlowFieldDefinition $definition,
        Grammar $grammar,
        ?string $tablePrefix = null,
        bool $coalesceSum = false,
    ): string {
        static::assertValidColumnIdentifier($definition->column);

        $rawColumn = $definition->column;

        if ($rawColumn !== '*' && $tablePrefix !== null) {
            $rawColumn = static::qualifyColumn($rawColumn, $tablePrefix);
        }

        $column = $rawColumn === '*' ? '*' : $grammar->wrap($rawColumn);
        $distinctPrefix = $definition->distinct && $definition->column !== '*' ? 'DISTINCT ' : '';
        $sum = "SUM({$distinctPrefix}{$column})";

        return match ($definition->method) {
            'sum' => $coalesceSum ? "COALESCE({$sum}, 0)" : $sum,
            'count' => $definition->distinct ? "COUNT(DISTINCT {$column})" : "COUNT({$column})",
            'avg', 'average' => "AVG({$distinctPrefix}{$column})",
            'min' => "MIN({$column})",
            'max' => "MAX({$column})",
            'exists' => 'CASE WHEN COUNT(*) > 0 THEN 1 ELSE 0 END',
            'doesnt_exist' => 'CASE WHEN COUNT(*) = 0 THEN 1 ELSE 0 END',
            default => throw new InvalidArgumentException("Unsupported FlowField method: {$definition->method}"),
        };
    }

    /**
     * Normalize raw SQL aggregate outputs to match Eloquent's per-method return semantics.
     *
     * @param  string  $method
     * @param  mixed  $raw
     * @return mixed
     */
    protected static function normalizeAggregateValue(string $method, mixed $raw): mixed
    {
        return match ($method) {
            'sum' => $raw ?? 0,
            'count' => is_numeric($raw) ? (int) $raw : 0,
            'exists' => (bool) ($raw ?? false),
            'doesnt_exist' => (bool) ($raw ?? true),
            default => $raw,
        };
    }

    /**
     * Resolve and validate that a parent model method returns an Eloquent Relation.
     *
     * @param  Model  $parent
     * @param  string  $relationName
     * @return Relation<*, *, *>
     */
    protected static function resolveRelation(Model $parent, string $relationName): Relation
    {
        $relation = $parent->{$relationName}();

        if (! $relation instanceof Relation) {
            throw new InvalidArgumentException(
                "FlowField relation '{$relationName}' on ".$parent::class.' must return an Eloquent Relation.'
            );
        }

        return $relation;
    }

    /**
     * Execute an inline one-of-many lookup on a HasOneOrMany or MorphOneOrMany relation,
     * applying base relation constraints and definition filters inside the selection query.
     *
     * @param  Model  $parent
     * @param  FlowFieldDefinition  $definition
     * @return mixed
     */
    protected static function calculateOfMany(Model $parent, FlowFieldDefinition $definition): mixed
    {
        if ($definition->method !== 'lookup') {
            throw new InvalidArgumentException(
                "FlowField 'ofMany' is only valid with method: 'lookup'. "
                ."Got: '{$definition->method}'."
            );
        }

        $ofMany = $definition->ofMany;

        if ($ofMany === null) {
            throw new InvalidArgumentException(
                "FlowField 'ofMany' selector is missing for field '{$definition->name}'."
            );
        }

        $relation = Relation::noConstraints(fn () => static::resolveRelation($parent, $definition->relation));

        if ($relation instanceof MorphOneOrMany) {
            $query = static::resolveRelation($parent, $definition->relation);
            $definition->applyWhere($query);
            $keyName = $relation->getRelated()->getKeyName();
            $columns = static::resolveOfManyColumns($ofMany, $definition->column, $keyName);
            $table = $relation->getRelated()->getTable();

            foreach ($columns as $col => $agg) {
                $query->orderBy(static::qualifyColumn($col, $table), $agg === 'MAX' ? 'desc' : 'asc');
            }

            return $query->value($definition->column);
        }

        if (! $relation instanceof HasOneOrMany) {
            throw new InvalidArgumentException(
                "FlowField 'ofMany' requires a HasOneOrMany relation. Got: ".$relation::class.'.'
            );
        }

        $relationQuery = $relation->getQuery();
        $removedScopes = $relationQuery->removedScopes();
        $unconstrainedQuery = $relationQuery->getQuery();
        $baseWheres = $unconstrainedQuery->wheres;
        $baseBindings = $unconstrainedQuery->getRawBindings()['where'] ?? [];

        $relatedClass = $relation->getRelated()::class;
        $foreignKey = $relation->getForeignKeyName();
        $localKey = $relation->getLocalKeyName();

        $hasOne = $parent->hasOne($relatedClass, $foreignKey, $localKey);
        if (! empty($removedScopes)) {
            $hasOne->getQuery()->withoutGlobalScopes($removedScopes);
        }
        $keyName = $hasOne->getRelated()->getKeyName();

        // Apply base relation constraints and definition filters inside the subquery
        // so ofMany selects the best matching record rather than filtering after selection.
        $applyConstraints = function (Builder $subQuery) use ($definition, $removedScopes, $baseWheres, $baseBindings): void {
            if (! empty($removedScopes)) {
                $subQuery->withoutGlobalScopes($removedScopes);
            }

            if (! empty($baseWheres)) {
                $subQuery->getQuery()->wheres = array_merge($subQuery->getQuery()->wheres, $baseWheres);
                $subQuery->getQuery()->addBinding($baseBindings, 'where');
            }

            $definition->applyWhere($subQuery);
        };

        $columns = static::resolveOfManyColumns($ofMany, $definition->column, $keyName);
        $query = $hasOne->ofMany($columns, $applyConstraints);

        $applyConstraints($query->getQuery());

        return $query->value($definition->column);
    }

    /**
     * Map an ofMany selector ('latest', 'oldest', 'max', 'min', or ['column', 'min'|'max'])
     * to the column-to-aggregate array expected by Eloquent's HasOne::ofMany().
     *
     * @param  string|array<int, string>  $ofMany
     * @param  string  $column
     * @param  string  $keyName
     * @return array<string, string>
     */
    public static function resolveOfManyColumns(string|array $ofMany, string $column, string $keyName): array
    {
        if ($ofMany === 'latest') {
            return [$keyName => 'MAX'];
        }

        if ($ofMany === 'oldest') {
            return [$keyName => 'MIN'];
        }

        if ($ofMany === 'max') {
            return [$column => 'MAX', $keyName => 'MAX'];
        }

        if ($ofMany === 'min') {
            return [$column => 'MIN', $keyName => 'MIN'];
        }

        if (is_array($ofMany)) {
            if (count($ofMany) !== 2
                || ! array_is_list($ofMany)
                || ! is_string($ofMany[0])
                || ! is_string($ofMany[1])
                || ! in_array(strtolower($ofMany[1]), ['min', 'max'], true)
            ) {
                throw new InvalidArgumentException(
                    "Invalid ofMany array format. Expected ['column', 'min'|'max']."
                );
            }

            $agg = strtoupper($ofMany[1]);

            return [$ofMany[0] => $agg, $keyName => $agg];
        }

        throw new InvalidArgumentException(
            "Unknown ofMany value: '{$ofMany}'. "
            ."Expected: 'latest', 'oldest', 'max', 'min', or ['column', 'aggregate']."
        );
    }
}
