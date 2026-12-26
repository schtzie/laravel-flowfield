<?php

namespace Schtzie\FlowField\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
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
        $definitions = static::getFlowFieldDefinitions();

        if (isset($definitions[$key])) {
            return FlowFieldCache::remember($this, $definitions[$key]->getCacheKeyName(), $definitions[$key]);
        }

        return parent::getAttribute($key);
    }

    /**
     * Recalculate and store the given FlowFields (or all declared fields when omitted).
     *
     * @param  string  ...$fields
     * @return static
     */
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
                foreach ($models as $model) {
                    $model->calcFlowFields(...$fields);
                }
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
     * Order query results by a FlowField aggregate using a correlated subquery.
     *
     * Preserves base relation constraints, isolates morph types, aliases self-referencing
     * relations, and leaves the query unchanged when the field name is unknown.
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

        // Constrain morph type so aggregates stay isolated per parent model class.
        if ($relation instanceof MorphOneOrMany) {
            $subQuery->where($morphPrefix.$relation->getMorphType(), $relation->getMorphClass());
        }

        $definition->applyWhere($subQuery);

        return $query->orderBy($subQuery, $direction);
    }

    /**
     * Build the SQL aggregate expression for a correlated orderByFlowField subquery
     * after validating and grammar-wrapping the column identifier.
     *
     * @param  FlowFieldDefinition  $definition
     * @param  Builder<Model>  $subQuery
     * @return string
     */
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
