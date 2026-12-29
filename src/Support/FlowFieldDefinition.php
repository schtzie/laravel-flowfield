<?php

namespace Schtzie\FlowField\Support;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use Schtzie\FlowField\Attributes\FlowField;

/**
 * Immutable value object representing a parsed #[FlowField] attribute, including
 * where-clause application, cache key naming, and relevant-column extraction.
 *
 * @phpstan-consistent-constructor
 */
class FlowFieldDefinition
{
    /**
     * Comparison operators recognized inside array where values to separate them from whereIn lists.
     */
    private const OPERATORS = ['>', '<', '>=', '<=', '!=', '<>', 'like', 'between', 'not_null', 'not_in', 'not_between', 'date'];

    /**
     * Comparison operators allowed as the second element of a 3-arg date clause.
     */
    private const DATE_OPERATORS = ['=', '>', '<', '>=', '<=', '!=', '<>'];

    /**
     * Supported FlowField aggregate and lookup methods.
     */
    public const SUPPORTED_METHODS = ['sum', 'count', 'avg', 'average', 'min', 'max', 'exists', 'doesnt_exist', 'lookup'];

    /**
     * Supported query strategies for orderByFlowField().
     */
    public const ORDER_BY_STRATEGIES = ['subquery', 'join'];

    /**
     * @param  string  $name
     * @param  string  $method
     * @param  string  $relation
     * @param  string  $column
     * @param  array<string, mixed>  $where
     * @param  ?int  $ttl
     * @param  ?string  $cacheKey
     * @param  bool  $distinct
     * @param  string|array<int, string>|null  $ofMany
     * @param  ?string  $orderByStrategy
     */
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
        public readonly ?string $orderByStrategy = null,
    ) {
        if (! in_array($this->method, self::SUPPORTED_METHODS, true)) {
            throw new InvalidArgumentException(
                "Unsupported FlowField method: {$this->method}"
            );
        }

        if ($this->ofMany !== null && $this->method !== 'lookup') {
            throw new InvalidArgumentException(
                "FlowField 'ofMany' is only valid with method: 'lookup'. Got: '{$this->method}'."
            );
        }

        if ($this->ttl !== null && $this->ttl < 0) {
            throw new InvalidArgumentException(
                "Invalid FlowField ttl '{$this->ttl}' for field '{$this->name}'. Expected a non-negative integer or null."
            );
        }

        if ($this->orderByStrategy !== null) {
            if (! in_array($this->orderByStrategy, self::ORDER_BY_STRATEGIES, true)) {
                throw new InvalidArgumentException(
                    "Invalid FlowField orderByStrategy '{$this->orderByStrategy}' for field '{$this->name}'. Expected 'subquery', 'join', or null."
                );
            }

            if ($this->orderByStrategy === 'join'
                && ($this->method === 'lookup'
                    || $this->ofMany !== null
                    || ! in_array($this->method, ['sum', 'count', 'avg', 'average', 'min', 'max', 'exists', 'doesnt_exist'], true))
            ) {
                throw new InvalidArgumentException(
                    "FlowField orderByStrategy 'join' is not supported for method '{$this->method}' or ofMany lookups on field '{$this->name}'."
                );
            }
        }
    }

    /**
     * Construct a FlowFieldDefinition from a resolved #[FlowField] attribute instance.
     *
     * @param  string  $name
     * @param  FlowField  $attribute
     * @return static
     */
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
            orderByStrategy: $attribute->orderByStrategy,
        );
    }

    /**
     * Return the custom cacheKey suffix when configured, otherwise the snake_case field name.
     *
     * @return string
     */
    public function getCacheKeyName(): string
    {
        return $this->cacheKey ?? $this->name;
    }

    /**
     * Apply all AND-combined where conditions (equality, null, whereIn, or operator clauses) to the query.
     *
     * @param  Builder<*>|Relation<*, *, *>  $query
     * @return Builder<*>|Relation<*, *, *>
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

    /**
     * Return unique column names referenced by aggregation, ofMany ordering, or where filters.
     *
     * @param  ?string  $relatedKeyName
     * @return array<int, string>
     */
    public function getRelevantColumns(?string $relatedKeyName = null): array
    {
        $columns = $this->column !== '*' ? [$this->column] : [];

        if ($this->ofMany === 'latest' || $this->ofMany === 'oldest') {
            $columns[] = $relatedKeyName ?? 'id';
        } elseif (is_array($this->ofMany) && isset($this->ofMany[0]) && is_string($this->ofMany[0])) {
            $columns[] = $this->ofMany[0];
        }

        return array_values(array_unique(array_merge($columns, array_keys($this->where))));
    }

    /**
     * Apply an operator array clause when valid, returning false so callers can fall back to whereIn().
     *
     * Throws InvalidArgumentException for exact lowercase operators with invalid arity or arguments.
     *
     * @param  Builder<*>|Relation<*, *, *>  $query
     * @param  string  $column
     * @param  array<int|string, mixed>  $value
     * @return bool
     */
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

        $count = count($value);

        if ($operator === 'date') {
            if ($count === 2) {
                if (is_string($value[1]) || $value[1] instanceof DateTimeInterface || $value[1] === null) {
                    $query->whereDate($column, $value[1]);

                    return true;
                }

                if ($isExact) {
                    throw new InvalidArgumentException(
                        "FlowField 'date' operator for column '{$column}' requires a string, DateTimeInterface, or null value."
                    );
                }

                return false;
            }

            if ($count === 3 && is_string($value[1]) && in_array($value[1], self::DATE_OPERATORS, true)) {
                if (is_string($value[2]) || $value[2] instanceof DateTimeInterface || $value[2] === null) {
                    $query->whereDate($column, $value[1], $value[2]);

                    return true;
                }

                if ($isExact) {
                    throw new InvalidArgumentException(
                        "FlowField 'date' operator for column '{$column}' requires a string, DateTimeInterface, or null value."
                    );
                }

                return false;
            }

            if ($isExact) {
                throw new InvalidArgumentException(
                    "FlowField 'date' operator for column '{$column}' requires 2 elements ['date', value] or 3 elements ['date', operator, value] with a valid comparison operator."
                );
            }

            return false;
        }

        $expectedArity = match ($operator) {
            'between', 'not_between' => 3,
            'not_null' => 1,
            default => 2,
        };

        if ($count !== $expectedArity) {
            if ($isExact) {
                throw new InvalidArgumentException(
                    "FlowField '{$value[0]}' operator for column '{$column}' requires exactly {$expectedArity} elements."
                );
            }

            return false;
        }

        if ($operator === 'not_in' && ! is_array($value[1])) {
            if ($isExact) {
                throw new InvalidArgumentException(
                    "FlowField 'not_in' operator for column '{$column}' requires its second element to be an array."
                );
            }

            return false;
        }

        match ($operator) {
            'between' => $query->whereBetween($column, [$value[1], $value[2]]),
            'not_between' => $query->whereNotBetween($column, [$value[1], $value[2]]),
            'not_in' => $query->whereNotIn($column, $value[1]),
            'not_null' => $query->whereNotNull($column),
            default => $query->where($column, $operator, $value[1]),
        };

        return true;
    }
}
