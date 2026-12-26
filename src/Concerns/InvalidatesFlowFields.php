<?php

namespace Schtzie\FlowField\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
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
     * Schedule cache invalidation (and optional auto_warm) after the current DB transaction commits.
     *
     * @param  class-string<Model>  $targetClass
     * @param  int|string  $parentId
     * @return void
     */
    protected function invalidateAndMaybeWarm(string $targetClass, int|string $parentId): void
    {
        if (! FlowFieldCache::usesFlowFields($targetClass)) {
            return;
        }

        // Defer invalidation/warm until commit so rolled-back writes never cache phantom values.
        $this->getConnection()->afterCommit(function () use ($targetClass, $parentId): void {
            FlowFieldCache::invalidateAll($targetClass, $parentId);

            if (config('flowfield.auto_warm', false)) {
                $parent = $targetClass::find($parentId);

                if ($parent) {
                    FlowFieldCache::warm($parent);
                }
            }
        });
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
