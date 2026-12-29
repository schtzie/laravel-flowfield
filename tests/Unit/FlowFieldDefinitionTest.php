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
        $oldest = new FlowFieldDefinition('oldest', 'lookup', 'entries', 'type', [], null, null, false, 'oldest');
        $custom = new FlowFieldDefinition('custom', 'lookup', 'entries', 'type', [], null, null, false, ['amount', 'max']);

        $this->assertNotContains('created_at', $latest->getRelevantColumns());
        $this->assertContains('id', $latest->getRelevantColumns());
        $this->assertContains('entry_uuid', $oldest->getRelevantColumns('entry_uuid'));
        $this->assertContains('amount', $custom->getRelevantColumns());
        $this->assertContains('type', $custom->getRelevantColumns());
    }

    public function test_constructor_rejects_invalid_method_and_of_many_on_non_lookup(): void
    {
        $caughtMethod = false;
        try {
            new FlowFieldDefinition('bad', 'median', 'entries', 'amount', [], null, null);
        } catch (InvalidArgumentException) {
            $caughtMethod = true;
        }
        $this->assertTrue($caughtMethod);

        $caughtOfMany = false;
        try {
            new FlowFieldDefinition('bad', 'count', 'entries', '*', [], null, null, false, 'latest');
        } catch (InvalidArgumentException) {
            $caughtOfMany = true;
        }
        $this->assertTrue($caughtOfMany);
    }

    public function test_constructor_allows_v2_deferred_definitions_for_semver_safety(): void
    {
        $lookupWildcard = new FlowFieldDefinition('lw', 'lookup', 'entries', '*', [], null, null, false, 'latest');
        $distinctMin = new FlowFieldDefinition('dm', 'min', 'entries', 'amount', [], null, null, true);
        $sumWildcard = new FlowFieldDefinition('sw', 'sum', 'entries', '*', [], null, null);

        $this->assertSame('*', $lookupWildcard->column);
        $this->assertTrue($distinctMin->distinct);
        $this->assertSame('*', $sumWildcard->column);
    }

    public function test_where_with_integer_list_uses_where_in(): void
    {
        $sql = $this->queryWithWhere(['id' => [1, 2, 3]])->toSql();
        $this->assertStringContainsString('in (?, ?, ?)', strtolower($sql));
    }

    public function test_not_in_operator_produces_where_not_in(): void
    {
        $query = $this->queryWithWhere(['type' => ['not_in', ['draft', 'void']]]);
        $this->assertStringContainsString('not in (?, ?)', strtolower($query->toSql()));
        $this->assertSame(['draft', 'void'], array_slice($query->getBindings(), -2));
    }

    public function test_not_in_with_wrong_arity_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['type' => ['not_in']]);
    }

    public function test_not_in_with_non_array_second_arg_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['type' => ['not_in', 'draft']]);
    }

    public function test_not_between_operator_produces_not_between_condition(): void
    {
        $query = $this->queryWithWhere(['amount' => ['not_between', 50, 150]]);
        $this->assertStringContainsString('not between ? and ?', strtolower($query->toSql()));
        $this->assertSame([50, 150], array_slice($query->getBindings(), -2));
    }

    public function test_not_between_with_wrong_arity_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['amount' => ['not_between', 50]]);
    }

    public function test_date_two_arg_operator(): void
    {
        $query = $this->queryWithWhere(['created_at' => ['date', '2026-01-15']]);
        $sql = strtolower($query->toSql());
        $this->assertStringContainsString('created_at', $sql);
        $this->assertStringContainsString('= cast(? as text)', $sql);
        $this->assertSame(['2026-01-15'], array_slice($query->getBindings(), -1));
    }

    public function test_date_three_arg_operator(): void
    {
        $query = $this->queryWithWhere(['created_at' => ['date', '>=', '2026-01-15']]);
        $sql = strtolower($query->toSql());
        $this->assertStringContainsString('created_at', $sql);
        $this->assertStringContainsString('>= cast(? as text)', $sql);
        $this->assertSame(['2026-01-15'], array_slice($query->getBindings(), -1));
    }

    public function test_date_uppercase_is_normalized(): void
    {
        $twoArg = $this->queryWithWhere(['created_at' => ['DATE', '2026-01-15']]);
        $threeArg = $this->queryWithWhere(['created_at' => ['DATE', '<', '2026-02-01']]);

        $this->assertStringContainsString('= cast(? as text)', strtolower($twoArg->toSql()));
        $this->assertStringContainsString('< cast(? as text)', strtolower($threeArg->toSql()));
    }

    public function test_date_with_invalid_operator_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['created_at' => ['date', 'like', '2026%']]);
    }

    public function test_date_with_non_string_operator_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['created_at' => ['date', 123, '2026-01-15']]);
    }

    public function test_date_with_wrong_arity_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['created_at' => ['date']]);
    }

    public function test_date_with_too_many_args_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queryWithWhere(['created_at' => ['date', '=', '2026-01-15', 'extra']]);
    }

    public function test_uppercase_new_operators_with_wrong_arity_or_type_fall_back_to_where_in(): void
    {
        $notIn = $this->queryWithWhere(['type' => ['NOT_IN', 'draft']])->toSql();
        $notBetween = $this->queryWithWhere(['type' => ['NOT_BETWEEN', 'other']])->toSql();
        $date = $this->queryWithWhere(['type' => ['DATE', 'a', 'b', 'c']])->toSql();

        $this->assertStringContainsString('in (?, ?)', strtolower($notIn));
        $this->assertStringContainsString('in (?, ?)', strtolower($notBetween));
        $this->assertStringContainsString('in (?, ?, ?, ?)', strtolower($date));
    }

    public function test_get_relevant_columns_includes_not_in_not_between_and_date_columns(): void
    {
        $def = $this->makeDefinition([
            'status' => ['not_in', ['draft', 'void']],
            'amount' => ['not_between', 10, 20],
            'posted_at' => ['date', '>=', '2026-01-01'],
        ]);

        $columns = $def->getRelevantColumns();
        $this->assertContains('status', $columns);
        $this->assertContains('amount', $columns);
        $this->assertContains('posted_at', $columns);
    }

    public function test_negative_ttl_throws_invalid_argument_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FlowFieldDefinition(
            name: 'balance',
            method: 'sum',
            relation: 'entries',
            column: 'amount',
            where: [],
            ttl: -1,
            cacheKey: null,
        );
    }

    public function test_zero_and_positive_ttl_are_accepted(): void
    {
        $zero = new FlowFieldDefinition('live', 'sum', 'entries', 'amount', [], 0, null);
        $positive = new FlowFieldDefinition('cached', 'sum', 'entries', 'amount', [], 60, null);

        $this->assertSame(0, $zero->ttl);
        $this->assertSame(60, $positive->ttl);
    }
}
