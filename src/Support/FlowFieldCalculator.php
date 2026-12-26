<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

/**
 * Executes aggregate, lookup, and inline ofMany queries for a FlowFieldDefinition
 * against a parent Eloquent model's relationship.
 */
class FlowFieldCalculator
{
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

        $query = $parent->{$definition->relation}();

        $definition->applyWhere($query);

        return match ($definition->method) {
            'sum' => $query->sum($definition->column),
            'count' => $definition->distinct
                ? $query->distinct()->count($definition->column)
                : $query->count($definition->column),
            'avg' => $query->avg($definition->column),
            'min' => $query->min($definition->column),
            'max' => $query->max($definition->column),
            'exists' => $query->exists(),
            // Returns null when no related record matches.
            'lookup' => $query->value($definition->column),
            default => throw new InvalidArgumentException("Unsupported FlowField method: {$definition->method}"),
        };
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

        $relation = Relation::noConstraints(fn () => $parent->{$definition->relation}());

        if ($relation instanceof MorphOneOrMany) {
            $query = $parent->{$definition->relation}();
            $definition->applyWhere($query);
            $keyName = $relation->getRelated()->getKeyName();
            $columns = static::resolveOfManyColumns($definition->ofMany, $definition->column, $keyName);
            $table = $relation->getRelated()->getTable();

            foreach ($columns as $col => $agg) {
                $qualified = str_contains($col, '.') ? $col : "{$table}.{$col}";
                $query->orderBy($qualified, $agg === 'MAX' ? 'desc' : 'asc');
            }

            return $query->value($definition->column);
        }

        if (! $relation instanceof HasOneOrMany) {
            throw new InvalidArgumentException(
                "FlowField 'ofMany' requires a HasOneOrMany relation. Got: ".$relation::class.'.'
            );
        }

        $unconstrainedQuery = $relation->getQuery()->getQuery();
        $baseWheres = $unconstrainedQuery->wheres;
        $baseBindings = $unconstrainedQuery->getRawBindings()['where'] ?? [];

        $relatedClass = $relation->getRelated()::class;
        $foreignKey = $relation->getForeignKeyName();
        $localKey = $relation->getLocalKeyName();

        $hasOne = $parent->hasOne($relatedClass, $foreignKey, $localKey);
        $keyName = $hasOne->getRelated()->getKeyName();

        // Apply base relation constraints and definition filters inside the subquery
        // so ofMany selects the best matching record rather than filtering after selection.
        $applyConstraints = function (Builder $subQuery) use ($definition, $baseWheres, $baseBindings): void {
            if (! empty($baseWheres)) {
                $subQuery->getQuery()->wheres = array_merge($subQuery->getQuery()->wheres, $baseWheres);
                $subQuery->getQuery()->addBinding($baseBindings, 'where');
            }

            $definition->applyWhere($subQuery);
        };

        $columns = static::resolveOfManyColumns($definition->ofMany, $definition->column, $keyName);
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
