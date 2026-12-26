<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use Schtzie\FlowField\Attributes\FlowField;

class FlowFieldDefinition
{
    /**
     * Recognized comparison operators for where conditions.
     * Used to disambiguate operator arrays from whereIn arrays.
     */
    private const OPERATORS = ['>', '<', '>=', '<=', '!=', '<>', 'like', 'between', 'not_null'];

    public function __construct(
        public readonly string $name,
        public readonly string $method,
        public readonly string $relation,
        public readonly string $column,
        public readonly array $where,
        public readonly ?int $ttl,
        public readonly ?string $cacheKey,
        public readonly bool $distinct = false,
        public readonly string|array|null $ofMany = null,
    ) {}

    public static function fromAttribute(string $name, FlowField $attribute): static
    {
        return new static(
            name: $name,
            method: $attribute->method,
            relation: $attribute->relation,
            column: $attribute->column,
            where: $attribute->where,
            ttl: $attribute->ttl,
            cacheKey: $attribute->cacheKey,
            distinct: $attribute->distinct,
            ofMany: $attribute->ofMany,
        );
    }

    public function getCacheKeyName(): string
    {
        return $this->cacheKey ?? $this->name;
    }

    /**
     * Apply all where conditions to the query.
     *
     * Supported syntaxes:
     *   ['column' => 'value']                     → WHERE column = 'value'
     *   ['column' => null]                         → WHERE column IS NULL
     *   ['column' => ['val1', 'val2']]             → WHERE column IN (val1, val2)
     *   ['column' => ['>', 100]]                   → WHERE column > 100
     *   ['column' => ['>=', 100]]                  → WHERE column >= 100
     *   ['column' => ['<=', 100]]                  → WHERE column <= 100
     *   ['column' => ['!=', 'x']]                  → WHERE column != 'x'
     *   ['column' => ['like', '%foo%']]             → WHERE column LIKE '%foo%'
     *   ['column' => ['between', 10, 99]]           → WHERE column BETWEEN 10 AND 99
     *   ['column' => ['not_null']]                  → WHERE column IS NOT NULL
     */
    public function applyWhere(Builder|Relation $query): Builder|Relation
    {
        foreach ($this->where as $column => $value) {
            if ($value === null) {
                $query->whereNull($column);

                continue;
            }

            if (! is_array($value)) {
                $query->where($column, $value);

                continue;
            }

            if (! $this->applyOperatorClause($query, $column, $value)) {
                $query->whereIn($column, $value);
            }
        }

        return $query;
    }

    public function getRelevantColumns(): array
    {
        $columns = $this->column !== '*' ? [$this->column] : [];

        if ($this->ofMany === 'latest' || $this->ofMany === 'oldest') {
            $columns[] = 'created_at';
        } elseif (is_array($this->ofMany) && isset($this->ofMany[0]) && is_string($this->ofMany[0])) {
            $columns[] = $this->ofMany[0];
        }

        return array_values(array_unique(array_merge($columns, array_keys($this->where))));
    }

    protected function applyOperatorClause(Builder|Relation $query, string $column, array $value): bool
    {
        if (! isset($value[0]) || ! is_string($value[0]) || ! array_is_list($value)) {
            return false;
        }

        $operator = strtolower($value[0]);
        $isExact = in_array($value[0], self::OPERATORS, true);

        if (! $isExact && ! in_array($operator, self::OPERATORS, true)) {
            return false;
        }

        $expectedArity = match ($operator) {
            'between' => 3,
            'not_null' => 1,
            default => 2,
        };

        if (count($value) !== $expectedArity) {
            if ($isExact) {
                throw new InvalidArgumentException(
                    "FlowField '{$value[0]}' operator for column '{$column}' requires exactly {$expectedArity} elements."
                );
            }

            return false;
        }

        match ($operator) {
            'between' => $query->whereBetween($column, [$value[1], $value[2]]),
            'not_null' => $query->whereNotNull($column),
            default => $query->where($column, $operator, $value[1]),
        };

        return true;
    }
}
