<?php

namespace Schtzie\FlowField\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Schtzie\FlowField\Support\FlowFieldDefinition;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\TestCase;

/**
 * Unit tests for FlowFieldDefinition::applyWhere()
 *
 * Verifies that all supported where syntax variants generate the correct
 * SQL conditions without going through the full FlowField pipeline.
 * We use TestCustomer's real DB to inspect generated SQL via ->toSql().
 */
class FlowFieldDefinitionTest extends TestCase
{
    private function makeDefinition(array $where): FlowFieldDefinition
    {
        return new FlowFieldDefinition(
            name: 'test',
            method: 'count',
            relation: 'entries',
            column: '*',
            where: $where,
            ttl: null,
            cacheKey: null,
            distinct: false,
        );
    }

    private function queryWithWhere(array $where): Builder
    {
        $customer = TestCustomer::create(['name' => 'SQL Test']);
        $query = $customer->entries()->getQuery();
        $this->makeDefinition($where)->applyWhere($query);

        return $query;
    }

    // -------------------------------------------------------------------------
    // Scalar equality (existing behaviour — must remain unchanged)
    // -------------------------------------------------------------------------

    public function test_scalar_value_produces_equality_condition(): void
    {
        $sql = $this->queryWithWhere(['type' => 'invoice'])->toSql();
        $this->assertStringContainsString('"type" = ?', $sql);
    }

    // -------------------------------------------------------------------------
    // Array → whereIn (existing behaviour — must remain unchanged)
    // -------------------------------------------------------------------------

    public function test_plain_array_produces_where_in(): void
    {
        $sql = $this->queryWithWhere(['type' => ['invoice', 'credit']])->toSql();
        $this->assertStringContainsString('in (?', $sql);
    }

    // -------------------------------------------------------------------------
    // whereNull / whereNotNull (Feature 3)
    // -------------------------------------------------------------------------

    public function test_null_value_produces_where_null(): void
    {
        $sql = $this->queryWithWhere(['voided_at' => null])->toSql();
        $this->assertStringContainsString('is null', strtolower($sql));
    }

    public function test_not_null_operator_produces_where_not_null(): void
    {
        $sql = $this->queryWithWhere(['voided_at' => ['not_null']])->toSql();
        $this->assertStringContainsString('is not null', strtolower($sql));
    }

    // -------------------------------------------------------------------------
    // Comparison operators (Feature 2)
    // -------------------------------------------------------------------------

    public function test_greater_than_operator(): void
    {
        $sql = $this->queryWithWhere(['amount' => ['>', 0]])->toSql();
        $this->assertStringContainsString('"amount" > ?', $sql);
    }

    public function test_less_than_operator(): void
    {
        $sql = $this->queryWithWhere(['amount' => ['<', 100]])->toSql();
        $this->assertStringContainsString('"amount" < ?', $sql);
    }

    public function test_greater_than_or_equal_operator(): void
    {
        $sql = $this->queryWithWhere(['amount' => ['>=', 50]])->toSql();
        $this->assertStringContainsString('"amount" >= ?', $sql);
    }

    public function test_less_than_or_equal_operator(): void
    {
        $sql = $this->queryWithWhere(['amount' => ['<=', 50]])->toSql();
        $this->assertStringContainsString('"amount" <= ?', $sql);
    }

    public function test_not_equal_operator(): void
    {
        $sql = $this->queryWithWhere(['type' => ['!=', 'credit']])->toSql();
        $this->assertStringContainsString('"type" != ?', $sql);
    }

    public function test_like_operator(): void
    {
        $sql = $this->queryWithWhere(['type' => ['like', 'inv%']])->toSql();
        $this->assertStringContainsString('"type" like ?', strtolower($sql));
    }

    // -------------------------------------------------------------------------
    // Between (Feature 2)
    // -------------------------------------------------------------------------

    public function test_between_operator_produces_between_condition(): void
    {
        $sql = $this->queryWithWhere(['amount' => ['between', 50, 150]])->toSql();
        $this->assertStringContainsString('between', strtolower($sql));
    }

    // -------------------------------------------------------------------------
    // Multiple conditions in same where array — all ANDed
    // -------------------------------------------------------------------------

    public function test_multiple_conditions_are_all_applied(): void
    {
        $sql = $this->queryWithWhere([
            'type' => 'invoice',
            'amount' => ['>', 0],
        ])->toSql();

        $this->assertStringContainsString('"type" = ?', $sql);
        $this->assertStringContainsString('"amount" > ?', $sql);
    }

    public function test_mix_of_operator_and_plain_conditions(): void
    {
        $sql = $this->queryWithWhere([
            'type' => ['invoice', 'credit'], // whereIn
            'voided_at' => null,                  // whereNull
            'amount' => ['>=', 10],             // operator
        ])->toSql();

        $this->assertStringContainsString('in (?', $sql);
        $this->assertStringContainsString('is null', strtolower($sql));
        $this->assertStringContainsString('"amount" >= ?', $sql);
    }

    // -------------------------------------------------------------------------
    // getRelevantColumns — operator syntax still tracks the column name
    // -------------------------------------------------------------------------

    public function test_get_relevant_columns_includes_operator_where_columns(): void
    {
        $def = $this->makeDefinition(['amount' => ['>', 0], 'voided_at' => null]);
        $columns = $def->getRelevantColumns();

        $this->assertContains('amount', $columns);
        $this->assertContains('voided_at', $columns);
    }

    public function test_malformed_between_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['amount' => ['between', 50]]);
    }

    public function test_malformed_comparison_operator_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['amount' => ['>']]);
    }

    public function test_uppercase_operator_is_normalized(): void
    {
        $sql = $this->queryWithWhere(['type' => ['LIKE', 'inv%']])->toSql();
        $this->assertStringContainsString('"type" like ?', strtolower($sql));
    }

    public function test_uppercase_operator_with_wrong_arity_falls_back_to_where_in(): void
    {
        $sql = $this->queryWithWhere(['type' => ['BETWEEN', 'other']])->toSql();
        $this->assertStringContainsString('in (?', strtolower($sql));
    }

    public function test_get_relevant_columns_includes_of_many_ordering_column(): void
    {
        $latest = new FlowFieldDefinition('latest', 'lookup', 'entries', 'type', [], null, null, false, 'latest');
        $custom = new FlowFieldDefinition('custom', 'lookup', 'entries', 'type', [], null, null, false, ['amount', 'max']);

        $this->assertContains('created_at', $latest->getRelevantColumns());
        $this->assertContains('amount', $custom->getRelevantColumns());
        $this->assertContains('type', $custom->getRelevantColumns());
    }

    public function test_where_with_integer_list_uses_where_in(): void
    {
        $sql = $this->queryWithWhere(['id' => [1, 2, 3]])->toSql();
        $this->assertStringContainsString('in (?, ?, ?)', strtolower($sql));
    }
}
