<?php

namespace Schtzie\FlowField\Concerns;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;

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
        static::created(function (Model $model): void {
            $model->invalidateFlowFieldTargets();
        });

        static::updated(function (Model $model): void {
            $model->invalidateFlowFieldTargetsOnUpdate();
        });

        static::deleted(function (Model $model): void {
            $model->invalidateFlowFieldTargets();
        });

        if (method_exists(static::class, 'restored')) {
            static::restored(function (Model $model): void {
                $model->invalidateFlowFieldTargets();
            });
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
            $parentId = $this->getAttribute($foreignKey);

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
            $parentId = $this->getAttribute($foreignKey);
            $foreignKeyChanged = $this->wasChanged($foreignKey);

            if (! $foreignKeyChanged && ! $this->hasRelevantChanges($targetClass)) {
                continue;
            }

            if ($parentId !== null) {
                $this->invalidateAndMaybeWarm($targetClass, $parentId);
            }

            if ($foreignKeyChanged) {
                $oldParentId = $this->getOriginal($foreignKey);

                if ($oldParentId !== null && $oldParentId !== $parentId) {
                    $this->invalidateAndMaybeWarm($targetClass, $oldParentId);
                }
            }
        }

        // Polymorphic targets
        foreach ($this->morphFlowFieldTargets ?? [] as $target) {
            [$typeColumn, $idColumn] = $this->resolveMorphColumns($target);

            $rawType = $this->getAttribute($typeColumn);
            $parentId = $this->getAttribute($idColumn);
            $morphChanged = $this->wasChanged($typeColumn) || $this->wasChanged($idColumn);
            $parentClass = is_string($rawType) ? $this->resolveTargetClass($rawType) : null;

            // Skip if morph pointer unchanged AND no relevant column changes for this parent
            if (! $morphChanged && $parentClass !== null && ! $this->hasRelevantChanges($parentClass)) {
                continue;
            }

            if ($parentClass !== null && $parentId !== null) {
                $this->invalidateAndMaybeWarm($parentClass, $parentId);
            }

            // If the morph target was reassigned, also invalidate the OLD parent
            if ($morphChanged) {
                $rawOldType = $this->getOriginal($typeColumn);
                $oldParentId = $this->getOriginal($idColumn);
                $oldParentClass = is_string($rawOldType) ? $this->resolveTargetClass($rawOldType) : null;

                if ($oldParentClass !== null && $oldParentId !== null
                    && ($oldParentClass !== $parentClass || $oldParentId !== $parentId)
                ) {
                    $this->invalidateAndMaybeWarm($oldParentClass, $oldParentId);
                }
            }
        }
    }

    /**
     * Schedule cache invalidation (and optional auto_warm and multi-hop propagation)
     * after the current DB transaction commits, or queue it inside FlowFieldBatch::defer().
     *
     * @param  class-string<Model>  $targetClass
     * @param  int|string  $parentId
     * @return void
     */
    protected function invalidateAndMaybeWarm(string $targetClass, int|string $parentId): void
    {
        $hasFlowFields = FlowFieldCache::usesFlowFields($targetClass);
        $canPropagate = static::usesInvalidatesFlowFields($targetClass);

        if (! $hasFlowFields && ! $canPropagate) {
            return;
        }

        $connectionName = $this->getConnectionName();
        $connection = $this->getConnection();
        $visited = [];

        if ($this->getKey() !== null) {
            $visited[static::visitedKey(static::class, $this->getKey(), $connectionName)] = true;
        }

        if (FlowFieldBatch::isActive()) {
            FlowFieldBatch::record($targetClass, $parentId, $connectionName, $connection);

            if ($canPropagate) {
                $this->propagateToAncestors($targetClass, $parentId, $connectionName, $connection, $visited, 1);
            }

            return;
        }

        // Defer invalidation/warm until commit so rolled-back writes never cache phantom values.
        $connection->afterCommit(function () use ($targetClass, $parentId, $connectionName, $hasFlowFields, $canPropagate, $visited): void {
            static::executeInvalidationChain($targetClass, $parentId, $connectionName, $hasFlowFields, $canPropagate, $visited, 0);
        });
    }

    /**
     * Invalidate a single target and recursively follow its declared parent targets
     * up to flowfield.max_invalidation_depth while preventing cycles.
     *
     * @param  class-string<Model>  $targetClass
     * @param  int|string  $parentId
     * @param  ?string  $connectionName
     * @param  bool  $hasFlowFields
     * @param  bool  $canPropagate
     * @param  array<string, bool>  $visited
     * @param  int  $depth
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
    ): void {
        $visitKey = static::visitedKey($targetClass, $parentId, $connectionName);

        if (isset($visited[$visitKey])) {
            return;
        }

        $visited[$visitKey] = true;

        if ($hasFlowFields) {
            FlowFieldCache::invalidateAll($targetClass, $parentId, $connectionName);
        }

        $autoWarm = $hasFlowFields && (bool) config('flowfield.auto_warm', false);
        $maxDepth = max(0, (int) config('flowfield.max_invalidation_depth', 5));
        $shouldLoadParent = $autoWarm || ($canPropagate && $depth < $maxDepth);

        if (! $shouldLoadParent) {
            return;
        }

        $parent = $targetClass::find($parentId);

        if (! $parent) {
            return;
        }

        if ($autoWarm) {
            FlowFieldCache::warm($parent);
        }

        if (! $canPropagate || $depth >= $maxDepth) {
            return;
        }

        foreach ($parent->collectDirectParentTargets() as [$nextClass, $nextId]) {
            static::executeInvalidationChain(
                $nextClass,
                $nextId,
                $parent->getConnectionName() ?? $connectionName,
                FlowFieldCache::usesFlowFields($nextClass),
                static::usesInvalidatesFlowFields($nextClass),
                $visited,
                $depth + 1,
            );
        }
    }

    /**
     * Queue ancestor target invalidations inside an active FlowFieldBatch::defer() scope.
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
        $maxDepth = max(0, (int) config('flowfield.max_invalidation_depth', 5));

        if ($depth > $maxDepth) {
            return;
        }

        $visitKey = static::visitedKey($targetClass, $parentId, $connectionName);

        if (isset($visited[$visitKey])) {
            return;
        }

        $visited[$visitKey] = true;
        $parent = $targetClass::find($parentId);

        if (! $parent || ! static::usesInvalidatesFlowFields($parent)) {
            return;
        }

        foreach ($parent->collectDirectParentTargets() as [$nextClass, $nextId]) {
            $nextConnection = $parent->getConnectionName() ?? $connectionName;
            FlowFieldBatch::record($nextClass, $nextId, $nextConnection, $connection);

            if (static::usesInvalidatesFlowFields($nextClass)) {
                $this->propagateToAncestors($nextClass, $nextId, $nextConnection, $connection, $visited, $depth + 1);
            }
        }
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
            $parentId = $this->getAttribute($foreignKey);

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
        if (is_string($model) && (! class_exists($model) || ! is_subclass_of($model, Model::class))) {
            return false;
        }

        return in_array(InvalidatesFlowFields::class, class_uses_recursive($model), true);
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
        return $class.':'.($connection ?? '').':'.$id;
    }

    /**
     * Determine whether any changed attribute affects a FlowField definition on the target model.
     *
     * @param  class-string<Model>  $targetClass
     * @return bool
     */
    protected function hasRelevantChanges(string $targetClass): bool
    {
        if (! FlowFieldCache::usesFlowFields($targetClass)) {
            return true;
        }

        $definitions = $targetClass::getFlowFieldDefinitions();
        $changedColumns = array_keys($this->getChanges());

        foreach ($definitions as $definition) {
            // Only count/exists over '*' without distinct or where filters cannot change on update.
            if (in_array($definition->method, ['count', 'exists'], true)
                && $definition->column === '*'
                && ! $definition->distinct
                && empty($definition->where)
            ) {
                continue;
            }

            $relevantColumns = $definition->getRelevantColumns();

            if (empty($relevantColumns)) {
                return true;
            }

            foreach ($relevantColumns as $column) {
                $unqualified = str_contains($column, '.')
                    ? substr($column, strrpos($column, '.') + 1)
                    : $column;

                if (in_array($unqualified, $changedColumns, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve a morph alias or class name to a concrete HasFlowFields model class, or null if invalid.
     *
     * @param  string  $rawType
     * @return class-string<Model>|null
     */
    private function resolveTargetClass(string $rawType): ?string
    {
        $resolved = Relation::getMorphedModel($rawType) ?? $rawType;

        return FlowFieldCache::usesFlowFields($resolved) ? $resolved : null;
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

            $rawType = $this->getAttribute($typeColumn);
            $parentId = $this->getAttribute($idColumn);
            $parentClass = is_string($rawType) ? $this->resolveTargetClass($rawType) : null;

            if ($parentClass !== null && $parentId !== null) {
                $pairs[] = [$parentClass, $parentId];
            }
        }

        return $pairs;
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
