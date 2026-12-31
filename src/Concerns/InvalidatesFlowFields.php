<?php

namespace Schtzie\FlowField\Concerns;

use BackedEnum;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use ReflectionProperty;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;

/**
 * Hooks Eloquent lifecycle events on source models to invalidate cached FlowFields
 * on declared $flowFieldTargets and $morphFlowFieldTargets after commit.
 */
trait InvalidatesFlowFields
{
    /**
     * Register created, updated, deleted, and (when available) restored model listeners.
     *
     * @return void
     */
    public static function bootInvalidatesFlowFields(): void
    {
        $invalidate = static function (Model $model): void {
            $model->invalidateFlowFieldTargets();
        };

        static::created($invalidate);

        static::updated(function (Model $model): void {
            $model->invalidateFlowFieldTargetsOnUpdate();
        });

        static::deleted($invalidate);

        if (method_exists(static::class, 'restored')) {
            static::restored($invalidate);
        }
    }

    /**
     * Invalidate all currently linked regular and polymorphic parent targets.
     *
     * @return void
     */
    protected function invalidateFlowFieldTargets(): void
    {
        foreach ($this->flowFieldTargets ?? [] as $targetClass => $foreignKey) {
            $parentId = $this->normalizeTargetId($this->getAttribute($foreignKey));

            if ($parentId !== null) {
                $this->invalidateAndMaybeWarm($targetClass, $parentId);
            }
        }

        foreach ($this->resolveMorphTargets() as [$parentClass, $parentId]) {
            $this->invalidateAndMaybeWarm($parentClass, $parentId);
        }
    }

    /**
     * Invalidate targets on update, skipping unchanged pointers with no relevant column diffs
     * and invalidating both old and new parents on reassignment.
     *
     * @return void
     */
    protected function invalidateFlowFieldTargetsOnUpdate(): void
    {
        foreach ($this->flowFieldTargets ?? [] as $targetClass => $foreignKey) {
            $foreignKeyChanged = $this->wasChanged($foreignKey);

            $this->invalidateTargetOnUpdate(
                $targetClass,
                $this->normalizeTargetId($this->getAttribute($foreignKey)),
                $foreignKeyChanged ? $targetClass : null,
                $foreignKeyChanged ? $this->normalizeTargetId($this->getOriginal($foreignKey)) : null,
                $foreignKeyChanged,
            );
        }

        foreach ($this->morphFlowFieldTargets ?? [] as $target) {
            [$typeColumn, $idColumn] = $this->resolveMorphColumns($target);

            $rawType = $this->resolveMorphTypeAttribute($typeColumn);
            $morphChanged = $this->wasChanged($typeColumn) || $this->wasChanged($idColumn);
            $rawOldType = $morphChanged ? $this->getOriginal($typeColumn) : null;

            $this->invalidateTargetOnUpdate(
                is_string($rawType) ? $this->resolveTargetClass($rawType) : null,
                $this->normalizeTargetId($this->getAttribute($idColumn)),
                is_string($rawOldType) ? $this->resolveTargetClass($rawOldType) : null,
                $morphChanged ? $this->normalizeTargetId($this->getOriginal($idColumn)) : null,
                $morphChanged,
            );
        }
    }

    /**
     * Invalidate a single updated target when relevant columns changed, plus the old parent on reassignment.
     *
     * Continues ancestor propagation even when $affectedFields is empty on a parent that also uses InvalidatesFlowFields.
     *
     * @param  class-string<Model>|null  $parentClass
     * @param  int|string|null  $parentId
     * @param  class-string<Model>|null  $oldParentClass
     * @param  int|string|null  $oldParentId
     * @param  bool  $pointerChanged
     * @return void
     */
    private function invalidateTargetOnUpdate(
        ?string $parentClass,
        int|string|null $parentId,
        ?string $oldParentClass,
        int|string|null $oldParentId,
        bool $pointerChanged,
    ): void {
        $affectedFields = (! $pointerChanged && $parentClass !== null) ? $this->getAffectedFields($parentClass) : null;

        if ($affectedFields !== null && empty($affectedFields)) {
            if ($parentClass !== null
                && $parentId !== null
                && static::usesInvalidatesFlowFields($parentClass)
                && static::hasAffectedAncestorForChanges($parentClass, array_keys($this->getChanges()), $this->getKeyName())
            ) {
                $this->invalidateAndMaybeWarm($parentClass, $parentId, []);
            }

            return;
        }

        if ($parentClass !== null && $parentId !== null) {
            $this->invalidateAndMaybeWarm($parentClass, $parentId, $affectedFields);
        }

        if ($pointerChanged
            && $oldParentClass !== null
            && $oldParentId !== null
            && ($oldParentClass !== $parentClass || $oldParentId !== $parentId)
        ) {
            $this->invalidateAndMaybeWarm($oldParentClass, $oldParentId);
        }
    }

    /**
     * Schedule cache invalidation (and optional selective auto_warm and multi-hop propagation)
     * after the current DB transaction commits, or queue it inside FlowFieldBatch::defer().
     *
     * @param  class-string<Model>  $targetClass
     * @param  int|string  $parentId
     * @param  ?array<int, string>  $affectedFields
     * @return void
     */
    protected function invalidateAndMaybeWarm(
        string $targetClass,
        int|string $parentId,
        ?array $affectedFields = null,
    ): void {
        $hasFlowFields = FlowFieldCache::usesFlowFields($targetClass);
        $canPropagate = static::usesInvalidatesFlowFields($targetClass);

        if (! $hasFlowFields && ! $canPropagate) {
            return;
        }

        $targetConnection = (new $targetClass)->getConnectionName() ?? $this->getConnectionName();
        $connection = $this->getConnection();
        $visited = [];

        if ($this->getKey() !== null) {
            $visited[static::visitedKey(static::class, $this->getKey(), $this->getConnectionName())] = true;
        }

        if (FlowFieldBatch::isActive()) {
            if ($hasFlowFields && $affectedFields !== []) {
                FlowFieldBatch::record($targetClass, $parentId, $targetConnection, $connection, propagate: false);
            }

            if ($canPropagate) {
                $this->propagateToAncestors($targetClass, $parentId, $targetConnection, $connection, $visited, 1);
            }

            return;
        }

        // Defer invalidation/warm until commit so rolled-back writes never cache phantom values.
        $connection->afterCommit(function () use ($targetClass, $parentId, $targetConnection, $hasFlowFields, $canPropagate, $visited, $affectedFields): void {
            static::executeInvalidationChain($targetClass, $parentId, $targetConnection, $hasFlowFields, $canPropagate, $visited, 0, $affectedFields);
        });
    }

    /**
     * Invalidate a single target (or only its affected fields) and recursively follow
     * its declared parent targets up to flowfield.max_invalidation_depth while preventing cycles.
     *
     * @param  class-string<Model>  $targetClass
     * @param  int|string  $parentId
     * @param  ?string  $connectionName
     * @param  bool  $hasFlowFields
     * @param  bool  $canPropagate
     * @param  array<string, bool>  $visited
     * @param  int  $depth
     * @param  ?array<int, string>  $affectedFields
     * @return void
     */
    protected static function executeInvalidationChain(
        string $targetClass,
        int|string $parentId,
        ?string $connectionName,
        bool $hasFlowFields,
        bool $canPropagate,
        array &$visited,
        int $depth,
        ?array $affectedFields = null,
    ): void {
        if (! static::claimVisit($visited, $targetClass, $parentId, $connectionName)) {
            return;
        }

        $invalidationFailed = false;

        if ($hasFlowFields) {
            FlowFieldCache::resetLastOperationFailure();

            if ($affectedFields !== null) {
                $definitions = $targetClass::getFlowFieldDefinitions();
                foreach ($affectedFields as $fieldName) {
                    if (isset($definitions[$fieldName])) {
                        FlowFieldCache::invalidate($targetClass, $parentId, $definitions[$fieldName]->getCacheKeyName(), $connectionName);

                        if (FlowFieldCache::lastOperationFailed()) {
                            $invalidationFailed = true;

                            break;
                        }
                    }
                }
            } else {
                FlowFieldCache::invalidateAll($targetClass, $parentId, $connectionName);
                $invalidationFailed = FlowFieldCache::lastOperationFailed();
            }
        }

        // Short-circuit auto_warm and downstream hops when cache store already failed under fail_open.
        if ($invalidationFailed) {
            return;
        }

        $autoWarm = $hasFlowFields && $affectedFields !== [] && (bool) config('flowfield.auto_warm', false);
        $maxDepth = static::maxInvalidationDepth();
        $shouldLoadParent = $autoWarm || ($canPropagate && $depth < $maxDepth);

        if (! $shouldLoadParent) {
            return;
        }

        $parent = null;

        if ($autoWarm) {
            $parentQuery = $connectionName !== null
                ? $targetClass::on($connectionName)
                : $targetClass::query();
            $parent = $parentQuery->find($parentId);

            if ($parent instanceof Model) {
                FlowFieldCache::warm($parent, $affectedFields);
            }
        }

        if (! $canPropagate || $depth >= $maxDepth) {
            return;
        }

        // Fall back to pointer-only loading (withTrashed) when auto_warm skipped a soft-deleted parent.
        if (! $parent instanceof Model) {
            $parent = static::loadParentForPropagation($targetClass, $parentId, $connectionName);
        }

        if (! $parent instanceof Model) {
            return;
        }

        foreach ($parent->collectDirectParentTargets() as [$nextClass, $nextId]) {
            $nextConnection = (new $nextClass)->getConnectionName() ?? $parent->getConnectionName() ?? $connectionName;

            static::executeInvalidationChain(
                $nextClass,
                $nextId,
                $nextConnection,
                FlowFieldCache::usesFlowFields($nextClass),
                static::usesInvalidatesFlowFields($nextClass),
                $visited,
                $depth + 1,
                null,
            );
        }
    }

    /**
     * Expose declared parent target metadata for static ancestor-relevance checks.
     *
     * Must be public because traits scope protected property access to the calling class in PHP.
     *
     * @internal
     *
     * @return array{targets: array<int, class-string<Model>>, has_morph: bool}
     */
    public function getFlowFieldStaticTargetMeta(): array
    {
        return [
            'targets' => array_keys($this->flowFieldTargets ?? []),
            'has_morph' => ! empty($this->morphFlowFieldTargets ?? []),
        ];
    }

    /**
     * Compute the minimal column list needed to read this model's parent target pointers during multi-hop propagation.
     *
     * Must be public because traits scope protected property access to the calling class in PHP.
     *
     * @return array<int, string>
     */
    public function getFlowFieldPropagationColumns(): array
    {
        $cols = [$this->getKeyName()];

        foreach ($this->flowFieldTargets ?? [] as $fk) {
            $cols[] = $fk;
        }

        foreach ($this->morphFlowFieldTargets ?? [] as $target) {
            [$typeCol, $idCol] = $this->resolveMorphColumns($target);
            $cols[] = $typeCol;
            $cols[] = $idCol;
        }

        return array_values(array_unique($cols));
    }

    /**
     * Queue ancestor target invalidations inside an active FlowFieldBatch::defer() scope.
     *
     * Deduplicates ancestor pointer loads across the entire defer() scope via FlowFieldBatch::claimPropagation().
     *
     * @param  class-string<Model>  $targetClass
     * @param  int|string  $parentId
     * @param  ?string  $connectionName
     * @param  ConnectionInterface  $connection
     * @param  array<string, bool>  $visited
     * @param  int  $depth
     * @return void
     */
    protected function propagateToAncestors(
        string $targetClass,
        int|string $parentId,
        ?string $connectionName,
        ConnectionInterface $connection,
        array &$visited,
        int $depth,
    ): void {
        if ($depth > static::maxInvalidationDepth()) {
            return;
        }

        $visitKey = static::visitedKey($targetClass, $parentId, $connectionName);

        if (! static::claimVisit($visited, $targetClass, $parentId, $connectionName)
            || ! FlowFieldBatch::claimPropagation($visitKey, $depth)
        ) {
            return;
        }

        $parent = static::loadParentForPropagation($targetClass, $parentId, $connectionName);

        if (! $parent || ! static::usesInvalidatesFlowFields($parent)) {
            return;
        }

        foreach ($parent->collectDirectParentTargets() as [$nextClass, $nextId]) {
            $nextConnection = (new $nextClass)->getConnectionName() ?? $parent->getConnectionName() ?? $connectionName;

            if (FlowFieldCache::usesFlowFields($nextClass)) {
                FlowFieldBatch::record($nextClass, $nextId, $nextConnection, $connection, propagate: false);
            }

            if (static::usesInvalidatesFlowFields($nextClass)) {
                $this->propagateToAncestors($nextClass, $nextId, $nextConnection, $connection, $visited, $depth + 1);
            }
        }
    }

    /**
     * Return the non-negative maximum parent hops for multi-hop invalidation.
     *
     * @return int
     */
    protected static function maxInvalidationDepth(): int
    {
        return max(0, (int) config('flowfield.max_invalidation_depth', 5));
    }

    /**
     * Load only the key and target pointer columns needed to continue propagation,
     * including soft-deleted intermediate records without warming them.
     *
     * @param  class-string<Model>  $targetClass
     * @param  int|string  $parentId
     * @param  ?string  $connectionName
     * @return ?Model
     */
    protected static function loadParentForPropagation(
        string $targetClass,
        int|string $parentId,
        ?string $connectionName = null,
    ): ?Model {
        $instance = new $targetClass;

        if ($connectionName !== null) {
            $instance->setConnection($connectionName);
        }

        $query = $instance->newQuery()
            ->select($instance->getFlowFieldPropagationColumns());

        if (in_array(SoftDeletes::class, class_uses_recursive($targetClass), true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        return $query->find($parentId);
    }

    /**
     * Mark a (class, id, connection) tuple as visited, returning false if it was already visited.
     *
     * @param  array<string, bool>  $visited
     * @param  string  $class
     * @param  int|string  $id
     * @param  ?string  $connection
     * @return bool
     */
    protected static function claimVisit(array &$visited, string $class, int|string $id, ?string $connection): bool
    {
        $visitKey = static::visitedKey($class, $id, $connection);

        if (isset($visited[$visitKey])) {
            return false;
        }

        $visited[$visitKey] = true;

        return true;
    }

    /**
     * Collect all direct regular and polymorphic (targetClass, targetId) parent pairs declared on this model.
     *
     * @return array<int, array{0: class-string<Model>, 1: int|string}>
     */
    public function collectDirectParentTargets(): array
    {
        $targets = [];

        foreach ($this->flowFieldTargets ?? [] as $targetClass => $foreignKey) {
            $parentId = $this->normalizeTargetId($this->getAttribute($foreignKey));

            if ($parentId !== null && (FlowFieldCache::usesFlowFields($targetClass) || static::usesInvalidatesFlowFields($targetClass))) {
                $targets[] = [$targetClass, $parentId];
            }
        }

        foreach ($this->resolveMorphTargets() as $pair) {
            $targets[] = $pair;
        }

        return $targets;
    }

    /**
     * Check whether a model instance or class string is a concrete Eloquent Model using InvalidatesFlowFields.
     *
     * @param  Model|string  $model
     * @return bool
     */
    protected static function usesInvalidatesFlowFields(Model|string $model): bool
    {
        return FlowFieldCache::usesInvalidatesFlowFields($model);
    }

    /**
     * Build the deduplication key used by multi-hop cycle protection.
     *
     * @param  string  $class
     * @param  int|string  $id
     * @param  ?string  $connection
     * @return string
     */
    protected static function visitedKey(string $class, int|string $id, ?string $connection): string
    {
        return $class."\0".($connection ?? '')."\0".$id;
    }

    /**
     * Return the specific FlowField names on the target model affected by this update,
     * or null when all fields should be invalidated.
     *
     * @param  class-string<Model>  $targetClass
     * @return ?array<int, string>
     */
    protected function getAffectedFields(string $targetClass): ?array
    {
        return static::getAffectedFieldsForColumns($targetClass, array_keys($this->getChanges()), $this->getKeyName());
    }

    /**
     * Determine whether any reachable ancestor class (up to max_invalidation_depth) could be
     * affected by the given changed columns, without executing SQL queries.
     *
     * Conservatively returns true if any class along the static chain declares $morphFlowFieldTargets.
     *
     * @param  class-string<Model>  $parentClass
     * @param  array<int, string>  $changedColumns
     * @param  string  $sourceKeyName
     * @return bool
     */
    protected static function hasAffectedAncestorForChanges(string $parentClass, array $changedColumns, string $sourceKeyName): bool
    {
        $maxDepth = static::maxInvalidationDepth();

        if ($maxDepth === 0) {
            return false;
        }

        /** @var array<string, bool> $visited */
        $visited = [$parentClass => true];
        /** @var array<int, array{0: class-string<Model>, 1: int}> $queue */
        $queue = [[$parentClass, 0]];

        while ($queue !== []) {
            [$currentClass, $depth] = array_shift($queue);

            if ($depth >= $maxDepth || ! static::usesInvalidatesFlowFields($currentClass)) {
                continue;
            }

            $instance = new $currentClass;

            if (! method_exists($instance, 'getFlowFieldStaticTargetMeta')) {
                continue;
            }

            /** @var array{targets: array<int, class-string<Model>>, has_morph: bool} $meta */
            $meta = $instance->getFlowFieldStaticTargetMeta();

            if ($meta['has_morph']) {
                return true;
            }

            foreach ($meta['targets'] as $nextClass) {
                if (isset($visited[$nextClass])) {
                    continue;
                }

                $visited[$nextClass] = true;

                if (FlowFieldCache::usesFlowFields($nextClass)) {
                    $affected = static::getAffectedFieldsForColumns($nextClass, $changedColumns, $sourceKeyName);

                    if ($affected === null || $affected !== []) {
                        return true;
                    }
                }

                if (static::usesInvalidatesFlowFields($nextClass) && $depth + 1 < $maxDepth) {
                    $queue[] = [$nextClass, $depth + 1];
                }
            }
        }

        return false;
    }

    /**
     * Return the specific FlowField names on $targetClass affected by $changedColumns,
     * or null when all fields should be invalidated.
     *
     * @param  class-string<Model>  $targetClass
     * @param  array<int, string>  $changedColumns
     * @param  string  $sourceKeyName
     * @return ?array<int, string>
     */
    protected static function getAffectedFieldsForColumns(string $targetClass, array $changedColumns, string $sourceKeyName): ?array
    {
        if (! FlowFieldCache::usesFlowFields($targetClass)) {
            return null;
        }

        $definitions = $targetClass::getFlowFieldDefinitions();
        $affected = [];

        foreach ($definitions as $name => $definition) {
            $hasBaseWheres = static::relationHasBaseWheres($targetClass, $definition->relation);

            // Base relation wheres (e.g. ->where('status', 'posted')) can flip membership on update for any method.
            if ($hasBaseWheres) {
                $affected[] = $name;

                continue;
            }

            // Only count/exists/doesnt_exist over '*' without distinct or $definition->where cannot change on update.
            if (in_array($definition->method, ['count', 'exists', 'doesnt_exist'], true)
                && $definition->column === '*'
                && ! $definition->distinct
                && empty($definition->where)
            ) {
                continue;
            }

            $relevantColumns = $definition->getRelevantColumns($sourceKeyName);

            if (empty($relevantColumns)) {
                $affected[] = $name;

                continue;
            }

            foreach ($relevantColumns as $column) {
                // Strip JSON selector suffix before table prefix so dotted paths like meta->nested.key resolve to 'meta'.
                $withoutJson = str_contains($column, '->')
                    ? substr($column, 0, (int) strpos($column, '->'))
                    : $column;

                $unqualified = str_contains($withoutJson, '.')
                    ? substr($withoutJson, strrpos($withoutJson, '.') + 1)
                    : $withoutJson;

                if (in_array($unqualified, $changedColumns, true)) {
                    $affected[] = $name;

                    break;
                }
            }
        }

        return $affected;
    }

    /**
     * Check (memoized per class/relation) whether a target model's relation declares base query wheres.
     *
     * @param  class-string<Model>  $targetClass
     * @param  string  $relationName
     * @return bool
     */
    private static function relationHasBaseWheres(string $targetClass, string $relationName): bool
    {
        return FlowFieldCache::memoizeRelationHasBaseWheres(
            $targetClass.'::'.$relationName,
            static function () use ($targetClass, $relationName): bool {
                if (! method_exists($targetClass, $relationName)) {
                    return false;
                }

                $relation = Relation::noConstraints(static fn () => (new $targetClass)->{$relationName}());

                if (! $relation instanceof Relation) {
                    return false;
                }

                return ! empty($relation->getQuery()->getQuery()->wheres);
            },
        );
    }

    /**
     * Normalize scalar or BackedEnum target IDs to int|string|null.
     *
     * @param  mixed  $id
     * @return int|string|null
     */
    private function normalizeTargetId(mixed $id): int|string|null
    {
        if ($id instanceof BackedEnum) {
            return $id->value;
        }

        return is_int($id) || is_string($id) ? $id : null;
    }

    /**
     * Resolve a morph alias or class name to a concrete HasFlowFields or InvalidatesFlowFields model class.
     *
     * @param  string  $rawType
     * @return class-string<Model>|null
     */
    private function resolveTargetClass(string $rawType): ?string
    {
        $resolved = FlowFieldCalculator::resolveMorphTargetClass($rawType);

        if ($resolved === null) {
            return null;
        }

        return (FlowFieldCache::usesFlowFields($resolved) || static::usesInvalidatesFlowFields($resolved))
            ? $resolved
            : null;
    }

    /**
     * Collect all valid (parentClass, parentId) pairs from $morphFlowFieldTargets.
     *
     * @return array<int, array{0: string, 1: int|string}>
     */
    private function resolveMorphTargets(): array
    {
        $pairs = [];

        foreach ($this->morphFlowFieldTargets ?? [] as $target) {
            [$typeColumn, $idColumn] = $this->resolveMorphColumns($target);

            $rawType = $this->resolveMorphTypeAttribute($typeColumn);
            $parentId = $this->normalizeTargetId($this->getAttribute($idColumn));
            $parentClass = is_string($rawType) ? $this->resolveTargetClass($rawType) : null;

            if ($parentClass !== null && $parentId !== null) {
                $pairs[] = [$parentClass, $parentId];
            }
        }

        return $pairs;
    }

    /**
     * Read a morph type value, falling back to MorphPivot's protected $morphClass
     * when older Laravel versions omit the morph type column from detach() attributes.
     *
     * @param  string  $typeColumn
     * @return mixed
     */
    private function resolveMorphTypeAttribute(string $typeColumn): mixed
    {
        $rawType = $this->getAttribute($typeColumn);

        if ($rawType !== null || ! ($this instanceof MorphPivot) || $this->getMorphType() !== $typeColumn) {
            return $rawType;
        }

        return (new ReflectionProperty(MorphPivot::class, 'morphClass'))->getValue($this);
    }

    /**
     * Resolve a morph target entry ('name' or ['type' => ..., 'id' => ...]) to its [typeColumn, idColumn] pair.
     *
     * @param  string|array{type: string, id: string}  $target
     * @return array{0: string, 1: string}
     */
    private function resolveMorphColumns(string|array $target): array
    {
        if (is_string($target)) {
            return ["{$target}_type", "{$target}_id"];
        }

        return [$target['type'], $target['id']];
    }
}
