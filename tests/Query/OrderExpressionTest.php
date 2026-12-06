<?php

namespace Laravue2\RestAPI\Tests\Query;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Laravue2\RestAPI\Exceptions\Parse\InvalidOrderingDefinitionException;
use Laravue2\RestAPI\Query\OrderExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OrderExpressionTest extends TestCase
{
    public function test_columns_get_their_direction_ascending_by_default(): void
    {
        $order = OrderExpression::parse(' floor desc,name, rooms.id ASC ');

        $this->assertSame([['floor', 'desc'], ['name', 'asc'], ['rooms.id', 'asc']], $order->columns());
    }

    public function test_the_columns_are_quoted_the_way_each_database_expects(): void
    {
        $pdo = function () {
            throw new RuntimeException('These tests only compile SQL.');
        };
        $order = OrderExpression::parse('floor desc, rooms.name');

        $postgres = (new PostgresConnection($pdo, 'test'))->query()->from('rooms');
        $order->applyTo($postgres);
        $this->assertSame('select * from "rooms" order by "floor" desc, "rooms"."name" asc', $postgres->toSql());

        $mysql = (new MySqlConnection($pdo, 'test'))->query()->from('rooms');
        $order->applyTo($mysql);
        $this->assertSame('select * from `rooms` order by `floor` desc, `rooms`.`name` asc', $mysql->toSql());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformed(): array
    {
        return [
            'empty' => [''],
            'trailing comma' => ['name asc,'],
            'unknown direction' => ['name ascending'],
            'backticks' => ['`name` asc'],
            'SQL after a column' => ['name; drop table rooms'],
            'an expression' => ['(select 1)'],
            'nulls last' => ['name desc nulls last'],
            'a column with three parts' => ['a.b.c'],
            'not a string' => [['name']],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_order_is_refused(mixed $order): void
    {
        $this->expectException(InvalidOrderingDefinitionException::class);

        OrderExpression::parse($order);
    }
}
