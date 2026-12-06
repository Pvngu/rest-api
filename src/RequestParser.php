<?php

namespace Laravue2\RestAPI;

use Laravue2\RestAPI\Exceptions\Parse\InvalidLimitException;
use Laravue2\RestAPI\Exceptions\Parse\InvalidFilterDefinitionException;
use Laravue2\RestAPI\Exceptions\Parse\InvalidOrderingDefinitionException;
use Laravue2\RestAPI\Exceptions\Parse\MaxLimitException;
use Laravue2\RestAPI\Exceptions\Parse\NotAllowedToFilterOnThisFieldException;
use Laravue2\RestAPI\Query\FilterExpression;
use Laravue2\RestAPI\Query\OrderExpression;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use Vinkla\Hashids\Facades\Hashids;

class RequestParser
{
	/**
	 * Checks if fields are specified correctly
	 */
	const FIELDS_REGEX = "/([a-zA-Z0-9\\_\\-\\:\\.\\(\\)]+(?'curly'\\{((?>[^{}]+)|(?&curly))*\\})?+)/";

	/**
	 * Extracts fields parts
	 */
	const FIELD_PARTS_REGEX = "/([^{.]+)(.limit\\(([0-9]+)\\)|.offset\\(([0-9]+)\\)|.order\\(([A-Za-z_]+)\\))*(\\{((?>[^{}]+)|(?R))*\\})?/i";

	/**
	 * Checks if filters are correctly specified
	 *
	 * @deprecated filters are parsed by Query\FilterExpression
	 */
	const FILTER_REGEX = "/(\\((?:[\\s]*(?:and|or)?[\\s]*[\\w\\.]+[\\s]+(?:eq|ne|gt|ge|lt|le|lk|in)[\\s]+(?:\\\"(?:[^\\\"\\\\]|\\\\.)*\\\"|\\d+(,\\d+)*(\\.\\d+(e\\d+)?)?|null|\\([\\s\\w\\d\\,\\\"\\-\\.]*\\))[\\s]*|(?R))*\\))/i";

	/**
	 * Extracts filter parts
	 *
	 * @deprecated filters are parsed by Query\FilterExpression
	 */
	const FILTER_PARTS_REGEX = "/([\\w\\.]+)[\\s]+(eq|ne|gt|ge|lt|le|lk|in)[\\s]+(\"(?:[^\"\\\\]|\\\\.)*\"|\\d+(?:,\\d+)*(?:\\.\\d+(?:e\\d+)?)?|null|\\([\\s\\w\\d\\,\\\"\\-\\.]*\\))/i";

	/**
	 * Checks if ordering is specified correctly
	 *
	 * @deprecated ordering is parsed by Query\OrderExpression
	 */
	const ORDER_FILTER = "/[\\s]*([\\w\\.]+)(?:[\\s](?!,))*(asc|desc|)/i";

	/**
	 * Full class reference to model this controller represents
	 *
	 * @var string
	 */
	protected $model = null;

	/**
	 * Table name corresponding to the model this controller is handling
	 *
	 * @var string
	 */
	private $table = null;

	/**
	 * Primary key of the model
	 *
	 * @var string
	 */
	private $primaryKey = null;

	/**
	 * Fields to be returned in response. This does not include relations
	 *
	 * @var array
	 */
	private $fields = [];

	/**
	 * Relations to be included in the response
	 *
	 * @var array
	 */
	private $relations = [];

	/**
	 * Relations to be counted
	 *
	 * @var array
	 */
	private $withCount = [];

	/**
	 * Number of results requested per page
	 *
	 * @var int
	 */
	private $limit = 10;

	/**
	 * Offset from where fetching should start
	 *
	 * @var int
	 */
	private $offset = 0;

	/**
	 * Ordering to be applied
	 *
	 * @var OrderExpression|null
	 */
	private $order = null;

	/**
	 * Filters to be applied
	 *
	 * @var FilterExpression|null
	 */
	private $filters = null;

	/**
	 * Attributes passed in request
	 *
	 * @var array
	 */
	private $attributes = [];

	public function __construct($model)
	{
		$this->model = $model;
		$this->primaryKey = call_user_func([new $this->model(), "getKeyName"]);

		$this->parseRequest();
	}

	/**
	 * @return array
	 */
	public function getFields()
	{
		return $this->fields;
	}

	/**
	 * @param array $fields
	 */
	public function setFields($fields)
	{
		$this->fields = $fields;
	}

	/**
	 * @return array
	 */
	public function getRelations()
	{
		return $this->relations;
	}

	/**
	 * @param array $relations
	 */
	public function setRelations($relations)
	{
		$this->relations = $relations;
	}

	/**
	 * @return int
	 */
	public function getLimit()
	{
		return $this->limit;
	}

	/**
	 * @return int
	 */
	public function getOffset()
	{
		return $this->offset;
	}

	/**
	 * @return OrderExpression|null the parsed `order=`; apply it with applyTo($query)
	 */
	public function getOrder()
	{
		return $this->order;
	}

	/**
	 * @return FilterExpression|null the parsed `filters=`; apply it with applyTo($query)
	 */
	public function getFilters()
	{
		return $this->filters;
	}

	/**
	 * @return array
	 */
	public function getAttributes()
	{
		return $this->attributes;
	}

	/**
	 * @return array
	 */
	public function getWithCount()
	{
		return $this->withCount;
	}

	/**
	 * Parse request and fill the parameters
	 * @return $this current controller object for chain method calling
	 * @throws InvalidFilterDefinitionException
	 * @throws InvalidOrderingDefinitionException
	 * @throws MaxLimitException
	 */
	protected function parseRequest()
	{
		if (request()->limit) {
			if (request()->limit <= 0) {
				throw new InvalidLimitException();
			} else if (request()->limit > config("api.maxLimit")) {
				throw new MaxLimitException();
			} else {
				$this->limit = request()->limit;
			}
		} else {
			$this->limit = config("api.defaultLimit");
		}

		if (request()->offset) {
			$this->offset = request()->offset;
		} else {
			$this->offset = 0;
		}

		$this->extractFields();
		$this->extractFilters();
		$this->extractOrdering();
		$this->extractWithCount();
		$this->loadTableName();

		$this->attributes = request()->all();

		return $this;
	}

	protected function extractFields()
	{
		if (request()->fields) {
			$this->parseFields(request()->fields);
		} else {
			// Else, by default, we only return default set of visible fields
			$fields = call_user_func($this->model . "::getDefaultFields");

			// We parse the default fields in same way as above so that, if
			// relations are included in default fields, they also get included
			$this->parseFields(implode(",", $fields));
		}

		if (!in_array($this->primaryKey, $this->fields)) {
			$this->fields[] = $this->primaryKey;
		}
	}

	protected function extractFilters()
	{
		$this->filters = null;

		if (request()->filters) {
			if (!is_string(request()->filters)) {
				throw new InvalidFilterDefinitionException();
			}

			$filters = "(" . request()->filters . ")";

			// Hashable: each listed hashid is swapped for its id wherever it appears
			if (request()->hashable) {
				if (!is_string(request()->hashable)) {
					throw new InvalidFilterDefinitionException();
				}

				foreach (explode(',', trim(request()->hashable, ',')) as $hashCode) {
					$convertedId = Hashids::decode($hashCode);

					if (count($convertedId) === 0) {
						throw new InvalidFilterDefinitionException();
					}

					$filters = str_replace($hashCode, $convertedId[0], $filters);
				}
			}

			$expression = FilterExpression::parse($filters);

			$filterable = call_user_func($this->model . "::getFilterableFields");

			foreach ($expression->columns() as $column) {
				if (!in_array($column, $filterable)) {
					throw new NotAllowedToFilterOnThisFieldException("Applying filter on field \"" . $column . "\" is not allowed");
				}
			}

			// A hashid compared with an id column stands for its id
			$expression->decodeIds(function ($value) {
				$decoded = Hashids::decode($value);

				return count($decoded) > 0 ? $decoded[0] : null;
			});

			$this->filters = $expression;
		}
	}

	protected function extractOrdering()
	{
		$this->order = null;

		if (request()->order) {
			$this->order = OrderExpression::parse(request()->order);
		}
	}

	/**
	 * Recursively parses fields to extract limit, ordering and their own fields
	 * and adds width relations
	 *
	 * @param $fields
	 */
	private function parseFields($fields)
	{
		// If fields parameter is set, parse it using regex
		preg_match_all(static::FIELDS_REGEX, $fields, $matches);

		if (!empty($matches[0])) {
			foreach ($matches[0] as $match) {

				preg_match_all(static::FIELD_PARTS_REGEX, $match, $parts);

				$fieldName = $parts[1][0];

				if (Str::contains($fieldName, ":") || call_user_func($this->model . "::relationExists", $fieldName)) {
					// If field name has a colon, we assume its a relations
					// OR
					// If method with field name exists in the class, we assume its a relation
					// This is default laravel behavior

					$limit = ($parts[3][0] == "") ? config("api.defaultLimit") : $parts[3][0];
					$offset = ($parts[4][0] == "") ? 0 : $parts[4][0];
					$order = ($parts[5][0] == "chronological") ? "chronological" : "reverse_chronological";

					if (!empty($parts[7][0])) {
						$subFields = explode(",", $parts[7][0]);
						// This indicates if user specified fields for relation or not
						$userSpecifiedFields = true;
					} else {
						$subFields = [];
						$userSpecifiedFields = false;
					}

					$fieldName = str_replace(":", ".", $fieldName);

					if (!isset($this->relations[$fieldName])) {
						$this->relations[$fieldName] = [
							"limit" => $limit,
							"offset" => $offset,
							"order" => $order,
							"fields" => $subFields,
							"userSpecifiedFields" => $userSpecifiedFields
						];
					} else {
						$this->relations[$fieldName]["limit"] = $limit;
						$this->relations[$fieldName]["offset"] = $offset;
						$this->relations[$fieldName]["order"] = $order;
						$this->relations[$fieldName]["fields"] = array_merge($this->relations[$fieldName]["fields"], $subFields);
					}

					// We also need to add the relation's foreign key field to select. If we don't,
					// relations always return null

					if (Str::contains($fieldName, ".")) {

						$relationNameParts = explode('.', $fieldName);
						$model = $this->model;

						$relation = null;

						foreach ($relationNameParts as $rp) {
							$relation = call_user_func([new $model(), $rp]);
							$model = $relation->getRelated();
						}

						// Its a multi level relations
						$fieldParts = explode(".", $fieldName);

						if ($relation instanceof BelongsTo) {
							$singular = $relation->getForeignKeyName();
						} else if ($relation instanceof HasOne || $relation instanceof HasMany) {
							$singular = $relation->getForeignKeyName();
						}

						// Unset last element of array
						unset($fieldParts[count($fieldParts) - 1]);

						$parent = implode(".", $fieldParts);

						if ($relation instanceof HasOne || $relation instanceof HasMany) {
							// For hasMany and HasOne, the foreign key is in current relation table, not in parent
							$this->relations[$fieldName]["fields"][] = $singular;
						} else {
							// The parent might already been set because we cannot rely on order
							// in which user sends relations in request
							if (!isset($this->relations[$parent])) {
								$this->relations[$parent] = [
									"limit" => config("api.defaultLimit"),
									"offset" => 0,
									"order" => "chronological",
									"fields" => isset($singular) ? [$singular] : [],
									"userSpecifiedFields" => true
								];
							} else {
								if (isset($singular)) {
									$this->relations[$parent]["fields"][] = $singular;
								}
							}
						}

						if ($relation instanceof BelongsTo) {
							$this->relations[$fieldName]["limit"] = max($this->relations[$fieldName]["limit"], $this->relations[$parent]["limit"]);
						} else if ($relation instanceof HasMany) {
							$this->relations[$fieldName]["limit"] = $this->relations[$fieldName]["limit"] * $this->relations[$parent]["limit"];
						}
					} else {

						$relation = call_user_func([new $this->model(), $fieldName]);

						if ($relation instanceof HasOne) {
							$keyField = explode(".", $relation->getQualifiedParentKeyName())[1];
						} else if ($relation instanceof BelongsTo) {
							$keyField = explode(".", $relation->getQualifiedForeignKeyName())[1];
						}

						if (isset($keyField) && !in_array($keyField, $this->fields)) {
							$this->fields[] = $keyField;
						}

						if ($relation instanceof BelongsTo) {
							$this->relations[$fieldName]["limit"] = max($this->relations[$fieldName]["limit"], $this->limit);
						} else if ($relation instanceof HasMany) {
							$this->relations[$fieldName]["limit"] = $this->relations[$fieldName]["limit"] * $this->limit;
						}
					}
				} else {
					// Else, its a normal field
					$this->fields[] = $fieldName;
				}
			}
		}
	}

	/**
	 * Load table name into the $table property
	 */
	private function loadTableName()
	{
		$this->table = call_user_func($this->model . "::getTableName");
	}

	/**
	 * Extract count relations from request
	 */
	protected function extractWithCount()
	{
		if (request()->with_count) {
			$relations = explode(',', request()->with_count);
			foreach ($relations as $relation) {
				$relation = trim($relation);
				if (call_user_func($this->model . "::relationExists", $relation)) {
					$this->withCount[] = $relation;
				}
			}
		}
	}
}
