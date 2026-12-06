<?php

namespace Laravue2\RestAPI\Query;

use Laravue2\RestAPI\Exceptions\Parse\InvalidOrderingDefinitionException;

/**
 * An `order=` value, parsed, and put on a query with orderBy, so the columns are quoted the way the database expects:
 * a comma-separated list of columns (`name`, `users.name`), each with an optional `asc` or `desc`.
 *
 *     price desc, name asc
 */
class OrderExpression
{
	const COLUMN = '(\w+(?:\.\w+)?)(?:\s+(asc|desc))?';

	const GRAMMAR = '/^\s*' . self::COLUMN . '\s*(?:,\s*' . self::COLUMN . '\s*)*$/Di';

	/**
	 * @var array list of [column, direction]
	 */
	private $columns = [];

	private function __construct()
	{
	}

	/**
	 * @param string $order
	 * @return static
	 * @throws InvalidOrderingDefinitionException when the value isn't well formed
	 */
	public static function parse($order)
	{
		if (!is_string($order) || preg_match(static::GRAMMAR, $order) !== 1) {
			throw new InvalidOrderingDefinitionException();
		}

		$parsed = new static();

		preg_match_all('/' . static::COLUMN . '/i', $order, $matches, PREG_SET_ORDER);

		foreach ($matches as $match) {
			$parsed->columns[] = [$match[1], isset($match[2]) && $match[2] !== '' ? strtolower($match[2]) : 'asc'];
		}

		return $parsed;
	}

	/**
	 * @return array list of [column, direction]
	 */
	public function columns()
	{
		return $this->columns;
	}

	/**
	 * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
	 * @return void
	 */
	public function applyTo($query)
	{
		foreach ($this->columns as $column) {
			$query->orderBy($column[0], $column[1]);
		}
	}
}
