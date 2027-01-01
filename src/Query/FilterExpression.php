<?php

namespace Laravue2\RestAPI\Query;

use Laravue2\RestAPI\Exceptions\Parse\InvalidFilterDefinitionException;

/**
 * A `filters=` value, parsed, and put on a query as where clauses with bindings: it reads the same on every database
 * Laravel supports, and no part of the value reaches the SQL as text.
 *
 * Terms (`column op value`) are joined by `and`/`or`, with parentheses for groups; `and` binds tighter than `or`, as in
 * SQL. The operators are eq, ne, gt, ge, lt, le, lk (LIKE, ignoring case) and in. A value is a double-quoted string
 * (backslash escapes), a number or null; `in` takes a parenthesised list of those or of bare words (`enabled`, a
 * hashid):
 *
 *     status eq "active" and (name lk "%ana%" or email lk "%ana%") and category_id in (3, 7)
 */
class FilterExpression
{
	/**
	 * The comparison each operator stands for (`in` is a whereIn)
	 */
	const OPERATORS = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'ge' => '>=', 'lt' => '<', 'le' => '<=', 'lk' => 'like'];

	/**
	 * A double-quoted string with backslash escapes, matched possessively so a long value can't exhaust PCRE's stack
	 */
	const STRING = '"(?:[^"\\\\]++|\\\\.)*+"';

	const NUMBER = '\d+(?:\.\d+(?:e\d+)?)?';

	const LIST_ITEM = '(?:' . self::STRING . '|' . self::NUMBER . '|[\w\-\.]+)';

	/**
	 * One token, read where the previous one ended: a term (tried first, so a column named like a join word stays a
	 * column), a parenthesis, or a join word not stuck to the word before it
	 */
	const TOKEN = '/\s*(?:'
		. '(?<column>\w+(?:\.\w+)?)\s+(?:'
		. '(?<op>eq|ne|gt|ge|lt|le|lk)\s+(?<value>' . self::STRING . '|' . self::NUMBER . '|null\b)'
		. '|in\s*\(\s*(?<list>' . self::LIST_ITEM . '(?:\s*,\s*' . self::LIST_ITEM . ')*)?\s*\)'
		. ')'
		. '|(?<open>\()'
		. '|(?<close>\))'
		. '|(?<!\w)(?<join>and|or)\b'
		. ')/Ai';

	/**
	 * The outermost group
	 *
	 * @var array
	 */
	private $root;

	/**
	 * @var array tokens, while parsing
	 */
	private $tokens = [];

	/**
	 * @var int the next token, while parsing
	 */
	private $position = 0;

	private function __construct()
	{
	}

	/**
	 * @param string $expression the whole value, which must be one parenthesised group: RequestParser wraps the
	 *                           request's `filters=` in parentheses
	 * @return static
	 * @throws InvalidFilterDefinitionException when the value isn't well formed
	 */
	public static function parse($expression)
	{
		if (!is_string($expression)) {
			throw new InvalidFilterDefinitionException();
		}

		$parsed = new static();
		$parsed->tokenize($expression);
		$parsed->root = $parsed->group();

		if ($parsed->position !== count($parsed->tokens)) {
			throw new InvalidFilterDefinitionException();
		}

		$parsed->tokens = [];

		return $parsed;
	}

	/**
	 * Every column the terms compare, as written (`name`, `users.name`)
	 *
	 * @return string[]
	 */
	public function columns()
	{
		$columns = [];

		$this->eachTerm($this->root, function (array &$term) use (&$columns) {
			$columns[] = $term['column'];
		});

		return array_values(array_unique($columns));
	}

	/**
	 * Swaps hashids for the ids they stand for, in terms on an id column (`id`, or a name ending in `_id`): the value
	 * of eq/ne and the items of in. A value $decode doesn't decode (it returns null) is left as it is.
	 *
	 * @param callable $decode a string → the id it encodes, or null
	 * @return $this
	 */
	public function decodeIds(callable $decode)
	{
		$this->eachTerm($this->root, function (array &$term) use ($decode) {
			$column = strtolower(substr(strrchr('.' . $term['column'], '.'), 1));

			if ($column !== 'id' && substr($column, -3) !== '_id') {
				return;
			}

			$swap = function ($value) use ($decode) {
				if (!is_string($value) || $value === '' || is_numeric($value)) {
					return $value;
				}

				$id = $decode($value);

				return $id === null ? $value : (string) $id;
			};

			if ($term['op'] === 'in') {
				$term['values'] = array_map($swap, $term['values']);
			} else if ($term['op'] === 'eq' || $term['op'] === 'ne') {
				$term['value'] = $swap($term['value']);
			}
		});

		return $this;
	}

	/**
	 * Adds the filter to the query as one nested group, so an `or` in it can't escape the conditions around it
	 *
	 * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
	 * @return void
	 */
	public function applyTo($query)
	{
		$root = $this->root;

		$query->where(function ($filters) use ($root) {
			static::applyGroup($filters, $root);
		});
	}

	private function tokenize($expression)
	{
		$offset = 0;
		$length = strlen($expression);

		while ($offset < $length && trim(substr($expression, $offset)) !== '') {
			if (preg_match(static::TOKEN, $expression, $match, 0, $offset) !== 1) {
				throw new InvalidFilterDefinitionException();
			}

			$offset += strlen($match[0]);

			if (isset($match['column']) && $match['column'] !== '') {
				$term = ['type' => 'term', 'column' => $match['column']];

				if (isset($match['op']) && $match['op'] !== '') {
					$term['op'] = strtolower($match['op']);
					$term['value'] = static::value($match['value']);
				} else {
					$term['op'] = 'in';
					$term['values'] = static::listValues(isset($match['list']) ? $match['list'] : '');
				}

				$this->tokens[] = $term;
			} else if (isset($match['open']) && $match['open'] !== '') {
				$this->tokens[] = ['type' => 'open'];
			} else if (isset($match['close']) && $match['close'] !== '') {
				$this->tokens[] = ['type' => 'close'];
			} else {
				$this->tokens[] = ['type' => 'join', 'join' => strtolower($match['join'])];
			}
		}
	}

	/**
	 * A string's text without its quotes and escapes, a number as typed, or null
	 *
	 * @param string $literal
	 * @return string|null
	 */
	private static function value($literal)
	{
		if (strcasecmp($literal, 'null') === 0) {
			return null;
		}

		if ($literal !== '' && $literal[0] === '"') {
			return preg_replace('/\\\\(.)/s', '$1', substr($literal, 1, -1));
		}

		return $literal;
	}

	/**
	 * @param string $list the items between the parentheses of an `in`
	 * @return array
	 */
	private static function listValues($list)
	{
		preg_match_all('/' . static::LIST_ITEM . '/i', $list, $items);

		return array_map(function ($item) {
			return static::value($item);
		}, $items[0]);
	}

	private function group()
	{
		$this->expect('open');

		$group = ['type' => 'group', 'items' => [$this->item()], 'joins' => []];

		while ($this->peek() === 'join') {
			$group['joins'][] = $this->tokens[$this->position++]['join'];
			$group['items'][] = $this->item();
		}

		$this->expect('close');

		return $group;
	}

	private function item()
	{
		$type = $this->peek();

		if ($type === 'open') {
			return $this->group();
		}

		if ($type !== 'term') {
			throw new InvalidFilterDefinitionException();
		}

		return $this->tokens[$this->position++];
	}

	private function peek()
	{
		return isset($this->tokens[$this->position]) ? $this->tokens[$this->position]['type'] : null;
	}

	private function expect($type)
	{
		if ($this->peek() !== $type) {
			throw new InvalidFilterDefinitionException();
		}

		$this->position++;
	}

	private function eachTerm(array &$group, callable $callback)
	{
		foreach ($group['items'] as &$item) {
			if ($item['type'] === 'group') {
				$this->eachTerm($item, $callback);
			} else {
				$callback($item);
			}
		}

		unset($item);
	}

	private static function applyGroup($query, array $group)
	{
		foreach ($group['items'] as $index => $item) {
			$boolean = $index === 0 ? 'and' : $group['joins'][$index - 1];

			if ($item['type'] === 'group') {
				$query->where(function ($nested) use ($item) {
					static::applyGroup($nested, $item);
				}, null, null, $boolean);
			} else {
				static::applyTerm($query, $item, $boolean);
			}
		}
	}

	private static function applyTerm($query, array $term, $boolean)
	{
		$column = $term['column'];

		if ($term['op'] === 'in') {
			// NULL is never IN a list
			$values = array_values(array_filter($term['values'], function ($value) {
				return $value !== null;
			}));

			$query->whereIn($column, $values, $boolean);

			return;
		}

		if ($term['value'] === null) {
			if ($term['op'] === 'eq') {
				$query->whereNull($column, $boolean);
			} else if ($term['op'] === 'ne') {
				$query->whereNotNull($column, $boolean);
			} else {
				// Any other comparison with NULL is never true
				$query->whereRaw('1 = 0', [], $boolean);
			}

			return;
		}

		// LIKE minds the case on Postgres only. Laravel 11+ has whereLike(), which uses ILIKE there
		if ($term['op'] === 'lk' && method_exists(\Illuminate\Database\Query\Builder::class, 'whereLike')) {
			$query->whereLike($column, $term['value'], false, $boolean);

			return;
		}

		$query->where($column, static::OPERATORS[$term['op']], $term['value'], $boolean);
	}
}
