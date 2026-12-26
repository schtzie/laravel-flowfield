<?php

namespace Schtzie\FlowField\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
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

trait HasFlowFields
{
    protected static array $flowFieldRegistry = [];

    /** @var array<class-string, array<int, string>> */
    protected static array $pendingWithFlowFields = [];

    /** @var array<class-string, bool> */
    protected static array $retrievedFallbackRegistered = [];

    public static function bootHasFlowFields(): void
    {
        static::resolveFlowFieldDefinitions();
    }

    public function getAttribute($key)
    {
        $definitions = static::getFlowFieldDefinitions();

        if (isset($definitions[$key])) {
            return FlowFieldCache::remember($this, $definitions[$key]->getCacheKeyName(), $definitions[$key]);
        }

        return parent::getAttribute($key);
    }

    public function calcFlowFields(string ...$fields): static
    {
        $definitions = static::getFlowFieldDefinitions();

        foreach ($this->resolveFieldList($definitions, $fields) as $field) {
            if (isset($definitions[$field])) {
                $definition = $definitions[$field];
                $value = FlowFieldCalculator::calculate($this, $definition);
                FlowFieldCache::put($this, $definition->getCacheKeyName(), $value, $definition->ttl);
            }
        }

        return $this;
    }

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
     * Return all (or specified) FlowField values as an associative array.
     *
     * Useful for API serialization, audit logging, or comparing field sets
     * without individually accessing each attribute.
     *
     * Cache behaviour is identical to normal attribute access:
     * values are served from cache when warm, calculated on miss.
     *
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
     * @return array<string, FlowFieldDefinition>
     */
    public static function getFlowFieldDefinitions(): array
    {
        static::resolveFlowFieldDefinitions();

        return static::$flowFieldRegistry[static::class] ?? [];
    }

    public function scopeWithFlowFields(Builder $query, string ...$fields): Builder
    {
        if (method_exists($query, 'afterQuery')) {
            $query->afterQuery(function ($models) use ($fields) {
                foreach ($models as $model) {
                    $model->calcFlowFields(...$fields);
                }
            });

            return $query;
        }

        // Laravel 10 lacks Builder::afterQuery(); register one listener per model
        // class instead of stacking a new permanent listener on every call.
        $modelClass = $query->getModel()::class;
        static::$pendingWithFlowFields[$modelClass] = $fields;

        if (! isset(static::$retrievedFallbackRegistered[$modelClass])) {
            static::$retrievedFallbackRegistered[$modelClass] = true;

            $modelClass::retrieved(function ($model) use ($modelClass) {
                if ($model::class !== $modelClass) {
                    return;
                }

                $pending = static::$pendingWithFlowFields[$modelClass] ?? null;

                if ($pending !== null) {
                    $model->calcFlowFields(...$pending);
                }
            });
        }

        return $query;
    }

    public function scopeOrderByFlowField(Builder $query, string $field, string $direction = 'asc'): Builder
    {
        $definitions = static::getFlowFieldDefinitions();

        if (! isset($definitions[$field])) {
            return $query;
        }

        $definition = $definitions[$field];
        $parent = new static;
        $relation = Relation::noConstraints(fn () => $parent->{$definition->relation}());

        if (! $relation instanceof HasOneOrMany) {
            throw new InvalidArgumentException(
                "FlowField 'orderByFlowField' requires a HasOneOrMany relation. Got: ".$relation::class.'.'
            );
        }

        $related = $relation->getRelated();
        $relatedTable = $related->getTable();
        $parentTable = $parent->getTable();
        $foreignKey = $relation->getForeignKeyName();
        $localKey = $relation->getLocalKeyName();
        $subQuery = $relation->getQuery();

        if ($relatedTable === $parentTable) {
            $alias = 'ff_'.$relatedTable;
            $subQuery->from("{$relatedTable} as {$alias}");
            $subQuery->whereColumn("{$alias}.{$foreignKey}", "{$parentTable}.{$localKey}");
            $morphPrefix = "{$alias}.";
        } else {
            $subQuery->whereColumn("{$relatedTable}.{$foreignKey}", "{$parentTable}.{$localKey}");
            $morphPrefix = '';
        }

        $subQuery->selectRaw($this->buildAggregateExpression($definition, $subQuery));

        // For polymorphic relations (morphMany / morphOne), the correlated subquery
        // must also constrain on the morph-type column. Without this, the aggregate
        // spans ALL morph parent types — e.g. Post comments and Video comments would
        // be mixed together when ordering posts by comment_count.
        if ($relation instanceof MorphOneOrMany) {
            $subQuery->where($morphPrefix.$relation->getMorphType(), $relation->getMorphClass());
        }

        $definition->applyWhere($subQuery);

        return $query->orderBy($subQuery, $direction);
    }

    protected function buildAggregateExpression(FlowFieldDefinition $definition, Builder $subQuery): string
    {
        if (! preg_match('/^(\*|[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?)$/', $definition->column)) {
            throw new InvalidArgumentException("Invalid FlowField column identifier: {$definition->column}");
        }

        $column = $definition->column === '*'
            ? '*'
            : $subQuery->getQuery()->getGrammar()->wrap($definition->column);

        return match ($definition->method) {
            'sum' => "COALESCE(SUM({$column}), 0)",
            'count' => $definition->distinct
                ? "COUNT(DISTINCT {$column})"
                : "COUNT({$column})",
            'avg' => "AVG({$column})",
            'min' => "MIN({$column})",
            'max' => "MAX({$column})",
            'exists' => 'CASE WHEN COUNT(*) > 0 THEN 1 ELSE 0 END',
            // Lookup ordering via correlated subquery is not supported.
            // Use a standard orderBy() on the resolved value instead.
            'lookup' => throw new InvalidArgumentException(
                "FlowField 'lookup' does not support orderByFlowField. "
                ."Order by the related model's column directly."
            ),
            default => throw new InvalidArgumentException("Unsupported FlowField method: {$definition->method}"),
        };
    }

    /**
     * @param  array<string, FlowFieldDefinition>  $definitions
     * @param  array<int, string>  $fields
     * @return array<int, string>
     */
    private function resolveFieldList(array $definitions, array $fields): array
    {
        return empty($fields) ? array_keys($definitions) : $fields;
    }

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
