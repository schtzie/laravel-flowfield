<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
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
use Illuminate\Database\MySqlConnection;
use InvalidArgumentException;
use PDO;
use ReflectionClass;
use Throwable;

/**
 * Executes aggregate, lookup, and inline ofMany queries for a FlowFieldDefinition
 * against a parent Eloquent model's relationship.
 */
class FlowFieldCalculator
{
    private const COLUMN_IDENTIFIER_REGEX = '/\A(\*|[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?)\z/';

    private const IDENTIFIER_SEGMENT_REGEX = '/\A[A-Za-z_][A-Za-z0-9_]*\z/';

    private const WHERE_IN_CHUNK_SIZE = 500;

    /** @var array<string, bool> */
    protected static array $concreteModelCache = [];

    /** @var array<string, bool> */
    protected static array $windowSupportCache = [];

    /**
     * Clear memoized concrete-model checks (called by FlowFieldCache::resetMemoizedState()).
     *
     * @internal
     *
     * @return void
     */
    public static function resetMemoizedState(): void
    {
        static::$concreteModelCache = [];
    }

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

        if (static::isUnresolvedMorphToByProbe($parent, $definition->relation)) {
            return match ($definition->method) {
                'sum', 'count', 'avg', 'average', 'min', 'max', 'exists', 'doesnt_exist', 'lookup' => static::normalizeAggregateValue($definition->method, null),
                default => throw new InvalidArgumentException("Unsupported FlowField method: {$definition->method}"),
            };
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
            'count' => $definition->distinct && $definition->column !== '*'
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

            if (static::isUnresolvedMorphToByProbe($parent, $first->relation)) {
                foreach ($group as $def) {
                    $results[$def->name] = static::normalizeAggregateValue($def->method, null);
                }

                continue;
            }

            $query = static::resolveRelation($parent, $first->relation);

            if (static::isUnresolvedMorphTo($parent, $query)) {
                foreach ($group as $def) {
                    $results[$def->name] = static::normalizeAggregateValue($def->method, null);
                }

                continue;
            }

            $first->applyWhere($query);
            $query->reorder();
            $grammar = $query->getQuery()->getGrammar();
            $related = $query->getRelated();
            $tablePrefix = $related instanceof Model ? $related->getTable() : null;

            $selects = [];
            foreach ($group as $idx => $def) {
                $alias = "__ff_{$idx}";
                $selects[] = static::buildAggregateFragment($def, $grammar, $tablePrefix)." as {$alias}";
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
     * HasManyThrough, HasOneThrough, and MorphTo aggregates, plus window-function
     * batching for ofMany lookups and IN-clause batching for BelongsTo lookups.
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

        $firstKey = array_key_first($models);
        if ($firstKey === null) {
            return $results;
        }

        $sample = $models[$firstKey];
        $probe = new ($sample::class);
        $sampleConn = $sample->getConnectionName();
        if ($sampleConn !== null) {
            $probe->setConnection($sampleConn);
        }

        [$groups, $singles] = static::groupDefinitions($definitions);
        $fallbacks = [];

        foreach ($singles as $name => $def) {
            if ($def->ofMany !== null && static::calculateOfManyBatch($models, $probe, $def, $results)) {
                continue;
            }

            if ($def->method === 'lookup' && $def->ofMany === null && static::calculateBelongsToLookupBatch($models, $probe, $def, $results)) {
                continue;
            }

            $fallbacks[$name] = $def;
        }

        foreach ($groups as $group) {
            $first = $group[0];
            $relation = Relation::noConstraints(fn () => static::resolveRelation($probe, $first->relation));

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

            $parentKeys = static::dedupeScalarKeys($parentKeys);

            if (empty($parentKeys)) {
                continue;
            }

            $grammar = $query->getQuery()->getGrammar();
            $relatedTable = $relation->getRelated()->getTable();

            $first->applyWhere($query);
            $query->reorder();
            static::assertValidIdentifierSegments($groupKey);

            $selects = [$grammar->wrap($groupKey).' as __ff_fk'];
            foreach ($group as $idx => $def) {
                $selects[] = static::buildAggregateFragment($def, $grammar, $relatedTable)." as __ff_{$idx}";
            }

            $mapped = [];
            foreach (array_chunk($parentKeys, self::WHERE_IN_CHUNK_SIZE) as $chunk) {
                $chunkQuery = clone $query;
                $chunkQuery->whereIn($groupKey, $chunk);
                $rows = $chunkQuery->toBase()
                    ->select([])
                    ->selectRaw(implode(', ', $selects))
                    ->groupBy($groupKey)
                    ->get();

                foreach ($rows as $row) {
                    $fk = $row->__ff_fk;
                    if (is_int($fk) || is_string($fk)) {
                        $mapped[(string) $fk] = $row;
                    }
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
     * Batch a HasOneOrMany / MorphOneOrMany ofMany lookup using ROW_NUMBER() OVER (...)
     * with portable NULLS LAST semantics, returning false when the driver/version or
     * relation shape requires falling back to per-model calculation.
     *
     * @param  array<int, Model>  $models
     * @param  Model  $probe
     * @param  FlowFieldDefinition  $definition
     * @param  array<string, array<string, mixed>>  $results
     * @return bool
     */
    protected static function calculateOfManyBatch(
        array $models,
        Model $probe,
        FlowFieldDefinition $definition,
        array &$results,
    ): bool {
        if ($definition->method !== 'lookup' || $definition->ofMany === null || $definition->column === '*') {
            return false;
        }

        if (! preg_match(self::COLUMN_IDENTIFIER_REGEX, $definition->column)) {
            return false;
        }

        $relation = Relation::noConstraints(fn () => static::resolveRelation($probe, $definition->relation));

        if (! $relation instanceof HasOneOrMany) {
            return false;
        }

        $related = $relation->getRelated();
        $keyName = $related->getKeyName();

        if (! is_string($keyName) || $keyName === '') {
            return false;
        }

        $inner = $relation->getQuery();
        $base = $inner->getQuery();

        // Complex query shapes cannot be flattened safely into ROW_NUMBER() without changing semantics.
        if (! empty($base->limit)
            || ! empty($base->offset)
            || ! empty($base->groups)
            || ! empty($base->havings)
            || ! empty($base->unions)
            || ! empty($base->distinct)
        ) {
            return false;
        }

        $connection = $inner->getConnection();
        if (! $connection instanceof Connection || ! static::supportsWindowFunctions($connection)) {
            return false;
        }

        $relatedTable = $related->getTable();
        $localKey = $relation->getLocalKeyName();
        $qualifiedFk = static::qualifyColumn($relation->getForeignKeyName(), $relatedTable);
        $qualifiedVal = static::qualifyColumn($definition->column, $relatedTable);
        $columns = static::resolveOfManyColumns($definition->ofMany, $definition->column, $keyName);

        static::assertValidColumnIdentifier($qualifiedFk);
        static::assertValidColumnIdentifier($qualifiedVal);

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
                $results[(string) $pk][$definition->name] = null;
            }
        }

        $parentKeys = static::dedupeScalarKeys($parentKeys);

        if ($parentKeys === []) {
            return true;
        }

        if ($relation instanceof MorphOneOrMany) {
            $inner->where(static::qualifyColumn($relation->getMorphType(), $relatedTable), $relation->getMorphClass());
        }

        $definition->applyWhere($inner);

        $grammar = $base->getGrammar();
        $orderParts = [];
        $filterNullOrderCol = $definition->ofMany !== 'latest' && $definition->ofMany !== 'oldest';
        $firstOrderCol = true;

        foreach ($columns as $orderCol => $agg) {
            $qualifiedOrderCol = static::qualifyColumn($orderCol, $relatedTable);
            static::assertValidColumnIdentifier($qualifiedOrderCol);

            // Match Eloquent's ofMany() GROUP BY MAX/MIN behavior on all-NULL groups.
            if ($filterNullOrderCol && $firstOrderCol) {
                $inner->whereNotNull($qualifiedOrderCol);
            }

            $wrappedOrder = $grammar->wrap($qualifiedOrderCol);
            $dir = $agg === 'MAX' ? 'DESC' : 'ASC';
            $orderParts[] = "CASE WHEN {$wrappedOrder} IS NULL THEN 1 ELSE 0 END ASC, {$wrappedOrder} {$dir}";
            $firstOrderCol = false;
        }

        $inner->reorder();

        $wrappedFk = $grammar->wrap($qualifiedFk);
        $wrappedVal = $grammar->wrap($qualifiedVal);
        $orderBySql = implode(', ', $orderParts);
        $rowNumberSql = "ROW_NUMBER() OVER (PARTITION BY {$wrappedFk} ORDER BY {$orderBySql}) as __ff_rn";

        $mapped = [];
        foreach (array_chunk($parentKeys, self::WHERE_IN_CHUNK_SIZE) as $chunk) {
            $chunkInner = clone $inner;
            $chunkInner->whereIn($qualifiedFk, $chunk);
            $chunkBase = $chunkInner->toBase()
                ->select([])
                ->selectRaw("{$wrappedFk} as __ff_fk, {$wrappedVal} as __ff_val, {$rowNumberSql}");

            $rows = $connection->query()
                ->fromSub($chunkBase, '__ff_win')
                ->select(['__ff_fk', '__ff_val'])
                ->where('__ff_rn', 1)
                ->get();

            foreach ($rows as $row) {
                $fk = $row->__ff_fk;
                if (is_int($fk) || is_string($fk)) {
                    $mapped[(string) $fk] = $row->__ff_val;
                }
            }
        }

        foreach ($localToPrimary as $lkStr => $primaryKeys) {
            $val = array_key_exists($lkStr, $mapped) ? $mapped[$lkStr] : null;
            foreach ($primaryKeys as $pkStr) {
                $results[$pkStr][$definition->name] = $val;
            }
        }

        return true;
    }

    /**
     * Batch a BelongsTo (non-MorphTo) lookup using WHERE owner_key IN (...) queries.
     *
     * @param  array<int, Model>  $models
     * @param  Model  $probe
     * @param  FlowFieldDefinition  $definition
     * @param  array<string, array<string, mixed>>  $results
     * @return bool
     */
    protected static function calculateBelongsToLookupBatch(
        array $models,
        Model $probe,
        FlowFieldDefinition $definition,
        array &$results,
    ): bool {
        if ($definition->column === '*' || ! preg_match(self::COLUMN_IDENTIFIER_REGEX, $definition->column)) {
            return false;
        }

        $relation = Relation::noConstraints(fn () => static::resolveRelation($probe, $definition->relation));

        if (! $relation instanceof BelongsTo || $relation instanceof MorphTo) {
            return false;
        }

        $relatedTable = $relation->getRelated()->getTable();
        $foreignKey = $relation->getForeignKeyName();
        $qualifiedOwnerKey = static::qualifyColumn($relation->getOwnerKeyName(), $relatedTable);
        $qualifiedVal = static::qualifyColumn($definition->column, $relatedTable);

        static::assertValidColumnIdentifier($qualifiedOwnerKey);
        static::assertValidColumnIdentifier($qualifiedVal);

        $ownerIds = [];
        $fkToPrimary = [];

        foreach ($models as $model) {
            $pk = $model->getKey();
            if (! is_int($pk) && ! is_string($pk)) {
                continue;
            }

            $fk = $model->getAttribute($foreignKey);

            if (is_int($fk) || is_string($fk)) {
                $ownerIds[] = $fk;
                $fkToPrimary[(string) $fk][] = (string) $pk;
            } else {
                $results[(string) $pk][$definition->name] = null;
            }
        }

        $ownerIds = static::dedupeScalarKeys($ownerIds);

        if ($ownerIds === []) {
            return true;
        }

        $query = $relation->getQuery();
        $definition->applyWhere($query);
        $query->reorder();
        $grammar = $query->getQuery()->getGrammar();
        $wrappedOwner = $grammar->wrap($qualifiedOwnerKey);
        $wrappedVal = $grammar->wrap($qualifiedVal);

        $mapped = [];
        foreach (array_chunk($ownerIds, self::WHERE_IN_CHUNK_SIZE) as $chunk) {
            $chunkQuery = clone $query;
            $chunkQuery->whereIn($qualifiedOwnerKey, $chunk);
            $rows = $chunkQuery->toBase()
                ->select([])
                ->selectRaw("{$wrappedOwner} as __ff_fk, {$wrappedVal} as __ff_val")
                ->get();

            foreach ($rows as $row) {
                $fk = $row->__ff_fk;
                if (is_int($fk) || is_string($fk)) {
                    $mapped[(string) $fk] = $row->__ff_val;
                }
            }
        }

        foreach ($fkToPrimary as $fkStr => $primaryKeys) {
            $val = array_key_exists($fkStr, $mapped) ? $mapped[$fkStr] : null;
            foreach ($primaryKeys as $pkStr) {
                $results[$pkStr][$definition->name] = $val;
            }
        }

        return true;
    }

    /**
     * Proactively detect whether the database connection supports SQL window functions
     * without executing a probing query that could abort PostgreSQL transactions (25P02).
     *
     * @param  ConnectionInterface  $connection
     * @return bool
     */
    protected static function supportsWindowFunctions(ConnectionInterface $connection): bool
    {
        $driver = method_exists($connection, 'getDriverName') ? $connection->getDriverName() : '';
        $driver = is_string($driver) ? $driver : '';
        /** @phpstan-ignore function.alreadyNarrowedType */
        $isMaria = $connection instanceof MySqlConnection && method_exists($connection, 'isMaria') && $connection->isMaria();
        $version = '';

        if ($connection instanceof Connection) {
            /** @phpstan-ignore function.alreadyNarrowedType */
            if (method_exists($connection, 'getServerVersion')) {
                $version = $connection->getServerVersion();
            } else {
                try {
                    $raw = $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
                    if (is_string($raw)) {
                        $isMaria = $isMaria || stripos($raw, 'mariadb') !== false;
                        $version = preg_replace(['/^5\.5\.5-/', '/-MariaDB.*$/i'], '', $raw) ?? $raw;
                    }
                } catch (Throwable) {
                    $version = '';
                }
            }
        }

        $cacheKey = $driver.'|'.($isMaria ? 'maria' : '').'|'.$version;

        if (isset(static::$windowSupportCache[$cacheKey])) {
            return static::$windowSupportCache[$cacheKey];
        }

        $supported = match (true) {
            $driver === 'pgsql' => true,
            $driver === 'mariadb' || $isMaria => $version !== '' && version_compare($version, '10.2.0', '>='),
            $driver === 'mysql' => $version !== '' && version_compare($version, '8.0.0', '>='),
            $driver === 'sqlite' => $version !== '' && version_compare($version, '3.25.0', '>='),
            $driver === 'sqlsrv' => $version !== '' && version_compare($version, '9.0', '>='),
            default => false,
        };

        return static::$windowSupportCache[$cacheKey] = $supported;
    }

    /**
     * Deduplicate int|string keys via a prefixed string map while preserving native
     * int vs string values for PDO parameter binding (and avoiding '01' == '1' collisions).
     *
     * @param  array<int, int|string>  $keys
     * @return array<int, int|string>
     */
    public static function dedupeScalarKeys(array $keys): array
    {
        $unique = [];

        foreach ($keys as $key) {
            $unique['k:'.$key] ??= $key;
        }

        return array_values($unique);
    }

    /**
     * Memoized guard verifying that a class string is an existing, concrete Eloquent Model subclass.
     *
     * Validates PHP FQCN syntax before class_exists() and caches only positive results so
     * untrusted invalid strings cannot trigger autoloading or grow static memory.
     *
     * @param  string  $class
     * @return bool
     *
     * @phpstan-assert-if-true class-string<Model> $class
     */
    protected static function isConcreteModelClass(string $class): bool
    {
        if (isset(static::$concreteModelCache[$class])) {
            return true;
        }

        if (! FlowFieldCache::isValidClassNameSyntax($class)
            || ! class_exists($class)
            || ! is_subclass_of($class, Model::class)
            || (new ReflectionClass($class))->isAbstract()
        ) {
            return false;
        }

        return static::$concreteModelCache[$class] = true;
    }

    /**
     * Resolve a raw morph type string while respecting Relation::requiresMorphMap().
     *
     * @internal
     *
     * @param  string  $rawType
     * @return class-string<Model>|null
     */
    public static function resolveMorphTargetClass(string $rawType): ?string
    {
        $mapped = Relation::getMorphedModel($rawType);
        $targetClass = $mapped ?? (Relation::requiresMorphMap() ? null : $rawType);

        if (! is_string($targetClass) || ! static::isConcreteModelClass($targetClass)) {
            return null;
        }

        return $targetClass;
    }

    /**
     * Probe a relation on an empty model instance before calling resolveRelation($parent, ...),
     * preventing Laravel's morphInstanceTo() from fataling on invalid/unmapped MorphTo targets.
     *
     * @param  Model  $parent
     * @param  string  $relationName
     * @return bool
     */
    protected static function isUnresolvedMorphToByProbe(Model $parent, string $relationName): bool
    {
        $probe = new ($parent::class);
        $conn = $parent->getConnectionName();
        if ($conn !== null) {
            $probe->setConnection($conn);
        }

        $probeRelation = Relation::noConstraints(fn () => static::resolveRelation($probe, $relationName));

        return $probeRelation instanceof MorphTo && static::isUnresolvedMorphTo($parent, $probeRelation);
    }

    /**
     * Batch a coalescible MorphTo aggregate group with one grouped query per distinct resolved morph type.
     *
     * Unresolved rows (null/empty morph type, null foreign key, or unresolvable type) receive
     * normalized empty values without executing SQL.
     *
     * @param  array<int, Model>  $models
     * @param  MorphTo  $sampleRelation
     * @param  array<int, FlowFieldDefinition>  $group
     * @param  array<string, array<string, mixed>>  $results
     * @return void
     *
     * @phpstan-ignore missingType.generics (MorphTo has 2 templates on Laravel 10-12/13.49 and 3 on newer 13.x)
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

            $targetClass = static::resolveMorphTargetClass($rawType);

            if ($targetClass === null) {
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
            $ownerIds = static::dedupeScalarKeys($partition['ids']);

            $grammar = $query->getQuery()->getGrammar();
            $first->applyWhere($query);
            $query->reorder();
            static::assertValidIdentifierSegments($groupKey);

            $selects = [$grammar->wrap($groupKey).' as __ff_fk'];
            foreach ($group as $idx => $def) {
                $selects[] = static::buildAggregateFragment($def, $grammar, $targetTable)." as __ff_{$idx}";
            }

            $mapped = [];
            foreach (array_chunk($ownerIds, self::WHERE_IN_CHUNK_SIZE) as $chunk) {
                $chunkQuery = clone $query;
                $chunkQuery->whereIn($groupKey, $chunk);
                $rows = $chunkQuery->toBase()
                    ->select([])
                    ->selectRaw(implode(', ', $selects))
                    ->groupBy($groupKey)
                    ->get();

                foreach ($rows as $row) {
                    $fk = $row->__ff_fk;
                    if (is_int($fk) || is_string($fk)) {
                        $mapped[(string) $fk] = $row;
                    }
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

        if (! is_string($type) || $type === '' || $id === null) {
            return true;
        }

        return static::resolveMorphTargetClass($type) === null;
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
     * Validate each dot-separated segment of a SQL table or column identifier
     * (supports optional schema prefixes such as public.orders.amount).
     *
     * @internal
     *
     * @param  string  $identifier
     * @return void
     */
    public static function assertValidIdentifierSegments(string $identifier): void
    {
        if ($identifier === '') {
            throw new InvalidArgumentException('Invalid FlowField SQL identifier: empty string.');
        }

        foreach (explode('.', $identifier) as $segment) {
            if (preg_match(self::IDENTIFIER_SEGMENT_REGEX, $segment) !== 1) {
                throw new InvalidArgumentException("Invalid FlowField SQL identifier: {$identifier}");
            }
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
            static::assertValidIdentifierSegments($tablePrefix);
            $rawColumn = static::qualifyColumn($rawColumn, $tablePrefix);
        }

        $column = $rawColumn === '*' ? '*' : $grammar->wrap($rawColumn);
        $distinctPrefix = $definition->distinct && $definition->column !== '*' ? 'DISTINCT ' : '';
        $sum = "SUM({$distinctPrefix}{$column})";

        return match ($definition->method) {
            'sum' => $coalesceSum ? "COALESCE({$sum}, 0)" : $sum,
            'count' => $definition->distinct && $definition->column !== '*' ? "COUNT(DISTINCT {$column})" : "COUNT({$column})",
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
            static::assertValidIdentifierSegments($table);
            $grammar = $query->getQuery()->getGrammar();
            $filterNullOrderCol = $ofMany !== 'latest' && $ofMany !== 'oldest';
            $firstOrderCol = true;
            $query->reorder();

            foreach ($columns as $col => $agg) {
                static::assertValidColumnIdentifier($col);
                $qualifiedCol = static::qualifyColumn($col, $table);

                if ($filterNullOrderCol && $firstOrderCol) {
                    $query->whereNotNull($qualifiedCol);
                }

                $wrappedCol = $grammar->wrap($qualifiedCol);
                $dir = $agg === 'MAX' ? 'DESC' : 'ASC';
                $query->orderByRaw("CASE WHEN {$wrappedCol} IS NULL THEN 1 ELSE 0 END ASC, {$wrappedCol} {$dir}");
                $firstOrderCol = false;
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
            static::assertValidColumnIdentifier($ofMany[0]);

            return [$ofMany[0] => $agg, $keyName => $agg];
        }

        throw new InvalidArgumentException(
            "Unknown ofMany value: '{$ofMany}'. "
            ."Expected: 'latest', 'oldest', 'max', 'min', or ['column', 'aggregate']."
        );
    }
}
