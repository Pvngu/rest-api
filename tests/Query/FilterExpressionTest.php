<?php

namespace Laravue2\RestAPI\Tests\Query;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\SQLiteConnection;
use Laravue2\RestAPI\Exceptions\Parse\InvalidFilterDefinitionException;
use Laravue2\RestAPI\Query\FilterExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FilterExpressionTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function grammars(): array
    {
        return [
            'mysql' => ['mysql', 'select * from `rooms` where (`status` = ? and (`name` like ? or `floor` like ?))'],
            'pgsql' => ['pgsql', 'select * from "rooms" where ("status" = ? and ("name"::text ilike ? or "floor"::text ilike ?))'],
            'sqlite' => ['sqlite', 'select * from "rooms" where ("status" = ? and ("name" like ? or "floor" like ?))'],
        ];
    }

    #[DataProvider('grammars')]
    public function test_terms_become_where_clauses_with_bindings_on_every_database(string $driver, string $sql): void
    {
        $query = $this->filtered('(status eq "active" and (name lk "%op%" or floor lk "%op%" ))', $driver);

        $this->assertSame($sql, $query->toSql());
        $this->assertSame(['active', '%op%', '%op%'], $query->getBindings());
    }

    public function test_each_operator_compares_as_its_sql_counterpart(): void
    {
        $query = $this->filtered('(a eq 1 and b ne 2 and c gt 3 and d ge 4 and e lt 5 and f le 6.5 and g lk "x%")');

        $this->assertSame(
            'select * from "rooms" where ("a" = ? and "b" != ? and "c" > ? and "d" >= ? and "e" < ? and "f" <= ? and "g"::text ilike ?)',
            $query->toSql()
        );
        $this->assertSame(['1', '2', '3', '4', '5', '6.5', 'x%'], $query->getBindings());
    }

    public function test_and_binds_tighter_than_or_and_groups_nest(): void
    {
        $query = $this->filtered('(a eq 1 or b eq 2 and (c eq 3 or (d eq 4)))');

        $this->assertSame(
            'select * from "rooms" where ("a" = ? or "b" = ? and ("c" = ? or ("d" = ?)))',
            $query->toSql()
        );
    }

    public function test_the_filter_is_one_group_so_its_or_cannot_escape_other_conditions(): void
    {
        $query = $this->query()->where('company_id', 7);

        FilterExpression::parse('(name eq "a" or name eq "b")')->applyTo($query);

        $this->assertSame('select * from "rooms" where "company_id" = ? and ("name" = ? or "name" = ?)', $query->toSql());
    }

    public function test_null_compares_as_is_null(): void
    {
        $query = $this->filtered('(a eq null and b ne NULL or c gt null)');

        $this->assertSame('select * from "rooms" where ("a" is null and "b" is not null or 1 = 0)', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    public function test_strings_lose_their_quotes_and_escapes_and_stay_values(): void
    {
        $query = $this->filtered('(name eq "Dr \"Smile\" room" or name eq "Back\\\\slash" or name eq "x) or (1 eq 1")');

        $this->assertSame('select * from "rooms" where ("name" = ? or "name" = ? or "name" = ?)', $query->toSql());
        $this->assertSame(['Dr "Smile" room', 'Back\\slash', 'x) or (1 eq 1'], $query->getBindings());
    }

    public function test_in_takes_strings_numbers_and_bare_words_and_never_matches_null(): void
    {
        $query = $this->filtered('(status in (enabled, "on hold", 3, null) and kind in ())');

        $this->assertSame('select * from "rooms" where ("status" in (?, ?, ?) and 0 = 1)', $query->toSql());
        $this->assertSame(['enabled', 'on hold', '3'], $query->getBindings());
    }

    public function test_keywords_are_read_whatever_their_case(): void
    {
        $query = $this->filtered('(a EQ "x" AND b In (1) OR c Lk "y")');

        $this->assertSame('select * from "rooms" where ("a" = ? and "b" in (?) or "c"::text ilike ?)', $query->toSql());
    }

    public function test_a_column_named_like_a_join_word_is_a_column(): void
    {
        $query = $this->filtered('(or eq 1 and and eq 2 and order_id eq 3)');

        $this->assertSame('select * from "rooms" where ("or" = ? and "and" = ? and "order_id" = ?)', $query->toSql());
    }

    public function test_table_qualified_columns_are_quoted_per_part(): void
    {
        $this->assertSame(
            'select * from "rooms" where ("rooms"."name" = ?)',
            $this->filtered('(rooms.name eq "a")')->toSql()
        );
    }

    public function test_columns_lists_every_compared_column_once(): void
    {
        $expression = FilterExpression::parse('(name lk "%a%" or (users.email lk "%a%" and name ne null) or id in (1))');

        $this->assertSame(['name', 'users.email', 'id'], $expression->columns());
    }

    public function test_hashids_are_decoded_only_for_id_columns(): void
    {
        $decode = fn (string $value) => ['M6q8' => 5, 'AdWN' => 9][$value] ?? null;

        $query = $this->query();
        FilterExpression::parse('(id eq "M6q8" and rooms.category_id in (M6q8, AdWN, zzzz, 12) and name eq "M6q8" and parent_id ne "4")')
            ->decodeIds($decode)
            ->applyTo($query);

        $this->assertSame(['5', '5', '9', 'zzzz', '12', 'M6q8', '4'], $query->getBindings());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformed(): array
    {
        return [
            'not a group' => ['name eq "a"'],
            'unbalanced parenthesis' => ['((name eq "a")'],
            'closing parenthesis too many' => ['(name eq "a"))'],
            'text after a term' => ['(name eq "a" please)'],
            'unknown operator' => ['(name like "a")'],
            'unterminated string' => ['(name eq "a)'],
            'unquoted word as the value' => ['(name eq Operatory)'],
            'two terms without and/or' => ['(name eq "a" floor eq 1)'],
            'leading and' => ['(and name eq "a")'],
            'trailing or' => ['(name eq "a" or)'],
            'empty group' => ['(() and name eq "a")'],
            'nothing at all' => ['()'],
            'doubled quote inside a string' => ['(name eq "a""b")'],
            'comma-separated number' => ['(floor eq 1,2)'],
            'join stuck to a number' => ['(floor eq 1and name eq "a")'],
            'SQL after a term' => ['(name eq "a") or 1=1 or (name eq "b")'],
            'single-quoted string' => ["(name eq 'a')"],
            'backtick column' => ['(`name` eq "a")'],
            'raw SQL in an in list' => ['(id in (1); drop table rooms)'],
            'a column with three parts' => ['(a.b.c eq 1)'],
            'not a string' => [['(name eq "a")']],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_filter_is_refused(mixed $expression): void
    {
        $this->expectException(InvalidFilterDefinitionException::class);

        FilterExpression::parse($expression);
    }

    private function filtered(string $expression, string $driver = 'pgsql'): Builder
    {
        $query = $this->query($driver);

        FilterExpression::parse($expression)->applyTo($query);

        return $query;
    }

    private function query(string $driver = 'pgsql'): Builder
    {
        $pdo = function () {
            throw new RuntimeException('These tests only compile SQL.');
        };

        $connection = match ($driver) {
            'mysql' => new MySqlConnection($pdo, 'test'),
            'pgsql' => new PostgresConnection($pdo, 'test'),
            'sqlite' => new SQLiteConnection($pdo, 'test'),
        };

        return $connection->query()->from('rooms');
    }
}
