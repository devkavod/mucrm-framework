<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use DateTimeInterface;
use InvalidArgumentException;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\query\expression;
use Stringable;

/**
 * Trait builds_wheres
 *
 * Fluent WHERE conditions for the query builder.
 *
 * Each method records an entry on `$this->wheres` (with a `type`) and pushes
 * values onto `$this->bindings` in the same order the placeholders (?)
 * appear in the SQL. Turning each `type` into SQL is the driver's grammar
 * ({@see \MUCRM\engine\eloquent\query\grammar::compile_where()}).
 *
 * Registered types:
 *   basic, null, in, between, column, date, date_part, like, raw,
 *   nested, Exists, NotExists, sub
 *
 * Every method accepts the `$boolean` connector ('AND' | 'OR') and has
 * `or_*` shortcuts for the common cases.
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 */
trait builds_wheres
{
    // Basic wheres

    /**
     * Adds a WHERE condition to the query.
     *
     * Accepted signatures:
     * - `where('col', 'value')`            → operator '='
     * - `where('col', '>', 'value')`
     * - `where('col', null)`               → col = NULL (never matches; use where_null())
     * - `where('col', 'IN', [1, 2])`       → delegates to where_in()
     * - `where(['col1' => 1, 'col2' => 2])` → several AND conditions
     * - `where(function ($q) { ... })`     → nested group (...)
     *
     * @param string|array|Closure|expression $column
     * @param mixed $operator Operator or value (when called with 2 arguments).
     * @param mixed $value
     * @param string $boolean 'AND' | 'OR'
     * @return builder
     */
    public function where($column, $operator = null, $value = null, string $boolean = 'AND'): builder
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        if (is_array($column)) {
            foreach ($column as $key => $val) {
                $this->where($key, '=', $val, $boolean);
            }

            return $this;
        }

        if ($column instanceof Closure) {
            return $this->where_nested($column, $boolean);
        }

        $operator = $this->sanitize_operator($operator ?? '=');

        if ($operator === 'IN' || $operator === 'NOT IN') {
            if (!is_array($value)) {
                throw new InvalidArgumentException("O operador {$operator} exige um array de valores.");
            }

            return $operator === 'IN'
                ? $this->where_in($column, $value, $boolean)
                : $this->where_not_in($column, $value, $boolean);
        }

        // NULL is bound as a value (historical behavior): `col = NULL` is never
        // true in SQL. We do not convert it to IS NULL implicitly, because a
        // variable that is null by mistake (a login with no user, for example)
        // would start matching rows whose column is empty. For IS NULL, call where_null().

        $this->wheres[] = [
            'type'     => 'basic',
            'column'   => $this->resolve_where_column($column),
            'operator' => $operator,
            'boolean'  => $this->sanitize_boolean($boolean),
        ];

        $this->bindings[] = $this->normalize_where_value($value);

        return $this;
    }

    /**
     * Adds a WHERE condition joined with OR.
     *
     * Accepts the same signatures as where(), including `or_where('col', 'value')`.
     *
     * @param string|array|Closure|expression $column
     * @param mixed $operator
     * @param mixed $value
     * @return builder
     */
    public function or_where($column, $operator = null, $value = null): builder
    {
        if (func_num_args() === 2) {
            return $this->where($column, '=', $operator, 'OR');
        }

        return $this->where($column, $operator, $value, 'OR');
    }

    /**
     * Compares two columns (no bindings).
     *
     * - `where_column('updated_at', 'created_at')`        → [updated_at] = [created_at]
     * - `where_column('stock', '<', 'min_stock')`
     * - `where_column('a', 'b', 'OR')` (the old signature) is still accepted.
     *
     * @param string $first
     * @param string|null $operator Operator, or the second column (with 2 arguments).
     * @param string|null $second
     * @param string $boolean
     * @return builder
     */
    public function where_column($first, $operator = null, $second = null, $boolean = 'AND'): builder
    {
        $args = func_num_args();

        if ($args === 2) {
            [$second, $operator] = [$operator, '='];
        } elseif ($args === 3 && $this->is_boolean_keyword($second) && !$this->is_operator($operator)) {
            // Legacy signature: where_column($first, $second, $boolean)
            [$boolean, $second, $operator] = [$second, $operator, '='];
        }

        $operator = $this->sanitize_operator($operator ?? '=');

        if (in_array($operator, ['IN', 'NOT IN', 'LIKE', 'NOT LIKE'], true)) {
            throw new InvalidArgumentException("Operador {$operator} não é suportado em where_column().");
        }

        $this->wheres[] = [
            'type'     => 'column',
            'first'    => $this->resolve_where_column($first),
            'operator' => $operator,
            'second'   => $this->resolve_where_column($second),
            'boolean'  => $this->sanitize_boolean($boolean),
        ];

        return $this;
    }

    /**
     * Compares the first column, cast to text, with a text column. Used by
     * where_has() on a polymorphic relation: the owner key (number or UUID) against the id
     * stored as text (attachable_id).
     */
    public function where_column_as_text(string $first, string $second, string $boolean = 'AND'): builder
    {
        $this->wheres[] = [
            'type'          => 'column',
            'first'         => $this->resolve_where_column($first),
            'operator'      => '=',
            'second'        => $this->resolve_where_column($second),
            'boolean'       => $this->sanitize_boolean($boolean),
            'first_as_text' => true,
        ];

        return $this;
    }

    /**
     * OR shortcut for where_column().
     */
    public function or_where_column($first, $operator = null, $second = null): builder
    {
        if (func_num_args() === 2) {
            return $this->where_column($first, '=', $operator, 'OR');
        }

        return $this->where_column($first, $operator, $second, 'OR');
    }

    // Lists and values

    /**
     * WHERE column IN (...).
     *
     * null and '' are dropped. An empty list becomes `1 = 0` (no rows),
     * which avoids the invalid SQL `IN ()`.
     *
     * @param string|expression $column
     * @param array $values
     * @param string $boolean
     * @return builder
     */
    public function where_in($column, array $values, string $boolean = 'AND'): builder
    {
        return $this->add_in_where($column, $values, $boolean, false);
    }

    /**
     * WHERE column NOT IN (...).
     *
     * An empty list becomes `1 = 1` (it restricts nothing), because "not in nothing" is always true.
     *
     * @param string|expression $column
     * @param array $values
     * @param string $boolean
     * @return builder
     */
    public function where_not_in($column, array $values, string $boolean = 'AND'): builder
    {
        return $this->add_in_where($column, $values, $boolean, true);
    }

    /**
     * OR shortcut for where_in().
     */
    public function or_where_in($column, array $values): builder
    {
        return $this->where_in($column, $values, 'OR');
    }

    /**
     * OR shortcut for where_not_in().
     */
    public function or_where_not_in($column, array $values): builder
    {
        return $this->where_not_in($column, $values, 'OR');
    }

    /**
     * WHERE column IS NULL.
     *
     * @param string|expression $column
     * @param string $boolean
     * @param bool $not true produces IS NOT NULL.
     * @return builder
     */
    public function where_null($column, string $boolean = 'AND', bool $not = false): builder
    {
        $this->wheres[] = [
            'type'    => 'null',
            'column'  => $this->resolve_where_column($column),
            'not'     => $not,
            'boolean' => $this->sanitize_boolean($boolean),
        ];

        return $this;
    }

    /**
     * WHERE column IS NOT NULL.
     */
    public function where_not_null($column, string $boolean = 'AND'): builder
    {
        return $this->where_null($column, $boolean, true);
    }

    /**
     * OR shortcut for where_null().
     */
    public function or_where_null($column): builder
    {
        return $this->where_null($column, 'OR');
    }

    /**
     * OR shortcut for where_not_null().
     */
    public function or_where_not_null($column): builder
    {
        return $this->where_null($column, 'OR', true);
    }

    /**
     * WHERE column BETWEEN ? AND ? (inclusive).
     *
     * @param string|expression $column
     * @param array{0:mixed,1:mixed} $values Exactly [start, end].
     * @param string $boolean
     * @param bool $not true produces NOT BETWEEN.
     * @return builder
     */
    public function where_between($column, array $values, string $boolean = 'AND', bool $not = false): builder
    {
        $values = array_values($values);

        if (count($values) !== 2) {
            throw new InvalidArgumentException('where_between exige um array com exatamente 2 valores [início, fim].');
        }

        if ($values[0] === null || $values[1] === null) {
            throw new InvalidArgumentException('where_between não aceita NULL como limite.');
        }

        $this->wheres[] = [
            'type'    => 'between',
            'column'  => $this->resolve_where_column($column),
            'not'     => $not,
            'boolean' => $this->sanitize_boolean($boolean),
        ];

        $this->bindings[] = $this->normalize_where_value($values[0]);
        $this->bindings[] = $this->normalize_where_value($values[1]);

        return $this;
    }

    /**
     * WHERE column NOT BETWEEN ? AND ?.
     */
    public function where_not_between($column, array $values, string $boolean = 'AND'): builder
    {
        return $this->where_between($column, $values, $boolean, true);
    }

    /**
     * OR shortcut for where_between().
     */
    public function or_where_between($column, array $values): builder
    {
        return $this->where_between($column, $values, 'OR');
    }

    /**
     * OR shortcut for where_not_between().
     */
    public function or_where_not_between($column, array $values): builder
    {
        return $this->where_between($column, $values, 'OR', true);
    }

    // Dates

    /**
     * Compares only the date part (Y-m-d) of a datetime column.
     *
     *   ->where_date('created_at', '2024-01-15')
     *   ->where_date('created_at', '>=', now()->sub_days(7))
     *
     * MySQL/PgSQL → DATE(column) = ?   |   SQL Server → CAST(column AS DATE) = ?
     *
     * @param string|expression $column
     * @param mixed $operator Operator or value (with 2 arguments).
     * @param mixed $value string, timestamp (int), or DateTimeInterface.
     * @param string $boolean
     * @return builder
     */
    public function where_date($column, $operator = null, $value = null, string $boolean = 'AND'): builder
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        $operator = $this->sanitize_comparison_operator($operator, 'where_date');

        $this->wheres[] = [
            'type'     => 'date',
            'column'   => $this->resolve_where_column($column),
            'operator' => $operator,
            'boolean'  => $this->sanitize_boolean($boolean),
        ];

        $this->bindings[] = $this->parse_where_date($value, 'where_date')->format('Y-m-d');

        return $this;
    }

    /**
     * OR shortcut for where_date().
     */
    public function or_where_date($column, $operator = null, $value = null): builder
    {
        if (func_num_args() === 2) {
            return $this->where_date($column, '=', $operator, 'OR');
        }

        return $this->where_date($column, $operator, $value, 'OR');
    }

    /**
     * Compares the day of the month (1–31) of a datetime column.
     *
     * MySQL → DAY(column)  |  SQL Server → DATEPART(day, column)  |  PgSQL → EXTRACT(DAY FROM column)
     */
    public function where_day($column, $operator = null, $value = null, string $boolean = 'AND'): builder
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->add_date_part_where('day', $column, $operator, $value, $boolean);
    }

    /**
     * Compares the month (1–12) of a datetime column.
     *
     * MySQL → MONTH(column)  |  SQL Server → DATEPART(month, column)  |  PgSQL → EXTRACT(MONTH FROM column)
     */
    public function where_month($column, $operator = null, $value = null, string $boolean = 'AND'): builder
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->add_date_part_where('month', $column, $operator, $value, $boolean);
    }

    /**
     * Compares the year (e.g. 2025) of a datetime column.
     *
     * MySQL → YEAR(column)  |  SQL Server → DATEPART(year, column)  |  PgSQL → EXTRACT(YEAR FROM column)
     */
    public function where_year($column, $operator = null, $value = null, string $boolean = 'AND'): builder
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->add_date_part_where('year', $column, $operator, $value, $boolean);
    }

    /**
     * OR shortcut for where_day().
     */
    public function or_where_day($column, $operator = null, $value = null): builder
    {
        return func_num_args() === 2
            ? $this->where_day($column, '=', $operator, 'OR')
            : $this->where_day($column, $operator, $value, 'OR');
    }

    /**
     * OR shortcut for where_month().
     */
    public function or_where_month($column, $operator = null, $value = null): builder
    {
        return func_num_args() === 2
            ? $this->where_month($column, '=', $operator, 'OR')
            : $this->where_month($column, $operator, $value, 'OR');
    }

    /**
     * OR shortcut for where_year().
     */
    public function or_where_year($column, $operator = null, $value = null): builder
    {
        return func_num_args() === 2
            ? $this->where_year($column, '=', $operator, 'OR')
            : $this->where_year($column, $operator, $value, 'OR');
    }

    // Advanced

    /**
     * Groups conditions in parentheses.
     *
     *   ->where('status', 1)
     *   ->where_nested(function ($q) {
     *       $q->where('role', 1)->or_where('role', 2);
     *   })
     *   → [status] = ? AND ([role] = ? OR [role] = ?)
     *
     * An empty group (a callback that adds no conditions) is ignored.
     *
     * @param Closure $callback Receives a fresh builder on the same table.
     * @param string $boolean
     * @param bool $not true produces NOT (...).
     * @return builder
     */
    public function where_nested(Closure $callback, string $boolean = 'AND', bool $not = false): builder
    {
        $query = new static($this->db, $this->table, $this->modelClass);
        $callback($query);

        return $this->add_nested_query($query, $boolean, $not);
    }

    /**
     * OR shortcut for where_nested().
     */
    public function or_where_nested(Closure $callback): builder
    {
        return $this->where_nested($callback, 'OR');
    }

    /**
     * WHERE EXISTS (subquery).
     *
     * Accepts a ready builder, or a Closure that receives an empty builder
     * (set the table with ->table('Name')):
     *
     *   ->where_exists(function ($q) {
     *       $q->table('orders')->where_column('orders.customer_id', 'customers.id');
     *   })
     *
     * The subquery bindings are merged at the exact point it appears in the SQL.
     *
     * @param builder|Closure $subquery
     * @param string $boolean
     * @param bool $not true produces NOT EXISTS.
     * @return builder
     */
    public function where_exists($subquery, string $boolean = 'AND', bool $not = false): builder
    {
        $subquery = $this->resolve_subquery($subquery, 'where_exists');

        $this->wheres[] = [
            'type'    => $not ? 'NotExists' : 'Exists',
            'query'   => $subquery,
            'merged'  => true,
            'boolean' => $this->sanitize_boolean($boolean),
        ];

        $this->merge_subquery_bindings($subquery);

        return $this;
    }

    /**
     * WHERE NOT EXISTS (subquery).
     *
     * @param builder|Closure $subquery
     * @param string $boolean
     * @return builder
     */
    public function where_not_exists($subquery, string $boolean = 'AND'): builder
    {
        return $this->where_exists($subquery, $boolean, true);
    }

    /**
     * OR shortcut for where_exists().
     */
    public function or_where_exists($subquery): builder
    {
        return $this->where_exists($subquery, 'OR');
    }

    /**
     * OR shortcut for where_not_exists().
     */
    public function or_where_not_exists($subquery): builder
    {
        return $this->where_exists($subquery, 'OR', true);
    }

    /**
     * Compares a column with the result of a subquery.
     *
     *   ->where_sub('salary', '>', function ($q) {
     *       $q->table('employees')->select_raw('AVG(salary)');
     *   })
     *   → [salary] > (SELECT AVG(salary) FROM [employees])
     *
     *   ->where_sub('Name', 'IN', $builder)  → [Name] IN (SELECT ...)
     *
     * The subquery must return a single column (and a single row for comparison
     * operators). Its bindings are inserted in the right position.
     *
     * @param string|expression $column
     * @param string $operator =, !=, <>, >, <, >=, <=, IN, NOT IN
     * @param builder|Closure $subquery
     * @param string $boolean
     * @return builder
     */
    public function where_sub($column, string $operator, $subquery, string $boolean = 'AND'): builder
    {
        $operator = $this->sanitize_operator($operator);

        if (in_array($operator, ['LIKE', 'NOT LIKE'], true)) {
            throw new InvalidArgumentException("Operador {$operator} não é suportado em where_sub().");
        }

        $subquery = $this->resolve_subquery($subquery, 'where_sub');

        $this->wheres[] = [
            'type'     => 'sub',
            'column'   => $this->resolve_where_column($column),
            'operator' => $operator,
            'query'    => $subquery,
            'merged'   => true,
            'boolean'  => $this->sanitize_boolean($boolean),
        ];

        $this->merge_subquery_bindings($subquery);

        return $this;
    }

    /**
     * OR shortcut for where_sub().
     */
    public function or_where_sub($column, string $operator, $subquery): builder
    {
        return $this->where_sub($column, $operator, $subquery, 'OR');
    }

    // Search

    /**
     * WHERE column LIKE ?.
     *
     * Wildcards (% and _) are part of the value: `where_like('Name', 'Maria%')`.
     *
     * Case sensitivity:
     *   - $case_sensitive = false (default): MySQL and SQL Server use the column collation
     *     (usually *_ci / CI_AS = case-insensitive); PostgreSQL uses ILIKE.
     *   - $case_sensitive = true: MySQL compares as binary, SQL Server forces
     *     COLLATE Latin1_General_CS_AS, PostgreSQL uses LIKE.
     *
     * @param string|expression $column
     * @param string $value Pattern, wildcards included.
     * @param string $boolean
     * @param bool $not true produces NOT LIKE.
     * @param bool $case_sensitive
     * @return builder
     */
    public function where_like($column, $value, string $boolean = 'AND', bool $not = false, bool $case_sensitive = false): builder
    {
        if ($value === null || is_array($value)) {
            throw new InvalidArgumentException('where_like exige um valor texto.');
        }

        $this->wheres[] = [
            'type'           => 'like',
            'column'         => $this->resolve_where_column($column),
            'not'            => $not,
            'case_sensitive' => $case_sensitive,
            'boolean'        => $this->sanitize_boolean($boolean),
        ];

        $this->bindings[] = (string) $this->normalize_where_value($value);

        return $this;
    }

    /**
     * WHERE column NOT LIKE ?.
     */
    public function where_not_like($column, $value, string $boolean = 'AND', bool $case_sensitive = false): builder
    {
        return $this->where_like($column, $value, $boolean, true, $case_sensitive);
    }

    /**
     * OR shortcut for where_like().
     */
    public function or_where_like($column, $value, bool $case_sensitive = false): builder
    {
        return $this->where_like($column, $value, 'OR', false, $case_sensitive);
    }

    /**
     * OR shortcut for where_not_like().
     */
    public function or_where_not_like($column, $value, bool $case_sensitive = false): builder
    {
        return $this->where_like($column, $value, 'OR', true, $case_sensitive);
    }

    // Multiple columns

    /**
     * At least ONE of the columns matches: (a op ? OR b op ?).
     *
     *   ->where_any(['name', 'email'], 'LIKE', '%maria%')
     *
     * @param array $columns
     * @param mixed $operator Operator or value (with 2 arguments).
     * @param mixed $value
     * @param string $boolean
     * @return builder
     */
    public function where_any(array $columns, $operator = null, $value = null, string $boolean = 'AND'): builder
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->add_multi_column_where($columns, $operator, $value, $boolean, 'OR', false, 'where_any');
    }

    /**
     * ALL of the columns match: (a op ? AND b op ?).
     */
    public function where_all(array $columns, $operator = null, $value = null, string $boolean = 'AND'): builder
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->add_multi_column_where($columns, $operator, $value, $boolean, 'AND', false, 'where_all');
    }

    /**
     * NONE of the columns match: NOT (a op ? OR b op ?).
     *
     * In SQL, rows whose columns are NULL satisfy neither the condition
     * nor its negation (three-valued logic).
     */
    public function where_none(array $columns, $operator = null, $value = null, string $boolean = 'AND'): builder
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->add_multi_column_where($columns, $operator, $value, $boolean, 'OR', true, 'where_none');
    }

    /**
     * OR shortcut for where_any().
     */
    public function or_where_any(array $columns, $operator = null, $value = null): builder
    {
        return func_num_args() === 2
            ? $this->where_any($columns, '=', $operator, 'OR')
            : $this->where_any($columns, $operator, $value, 'OR');
    }

    /**
     * OR shortcut for where_all().
     */
    public function or_where_all(array $columns, $operator = null, $value = null): builder
    {
        return func_num_args() === 2
            ? $this->where_all($columns, '=', $operator, 'OR')
            : $this->where_all($columns, $operator, $value, 'OR');
    }

    /**
     * OR shortcut for where_none().
     */
    public function or_where_none(array $columns, $operator = null, $value = null): builder
    {
        return func_num_args() === 2
            ? $this->where_none($columns, '=', $operator, 'OR')
            : $this->where_none($columns, $operator, $value, 'OR');
    }

    // Internals

    /**
     * Compatibility: used by where(Closure) in earlier versions.
     */
    protected function add_nested_where(Closure $callback, string $boolean): builder
    {
        return $this->where_nested($callback, $boolean);
    }

    /**
     * Registers an already filled builder as a nested group.
     */
    protected function add_nested_query(builder $query, string $boolean, bool $not = false): builder
    {
        if (empty($query->get_wheres())) {
            return $this;
        }

        $this->wheres[] = [
            'type'    => 'nested',
            'query'   => $query,
            'not'     => $not,
            'boolean' => $this->sanitize_boolean($boolean),
        ];

        foreach ($query->get_bindings() as $binding) {
            $this->bindings[] = $binding;
        }

        return $this;
    }

    protected function add_in_where($column, array $values, string $boolean, bool $not): builder
    {
        $values = array_values(array_filter($values, static fn ($value) => $value !== null && $value !== ''));

        foreach ($values as $value) {
            if (is_array($value)) {
                throw new InvalidArgumentException('where_in/where_not_in não aceita arrays aninhados.');
            }
        }

        $boolean = $this->sanitize_boolean($boolean);

        if (empty($values)) {
            $this->wheres[] = [
                'type'    => 'raw',
                'sql'     => $not ? '1 = 1' : '1 = 0',
                'boolean' => $boolean,
            ];

            return $this;
        }

        $this->wheres[] = [
            'type'    => 'in',
            'column'  => $this->resolve_where_column($column),
            'values'  => $values,
            'not'     => $not,
            'boolean' => $boolean,
        ];

        foreach ($values as $value) {
            $this->bindings[] = $this->normalize_where_value($value);
        }

        return $this;
    }

    protected function add_date_part_where(string $part, $column, $operator, $value, string $boolean): builder
    {
        $method   = "where_{$part}";
        $operator = $this->sanitize_comparison_operator($operator, $method);

        if ($value instanceof DateTimeInterface) {
            $value = (int) $value->format(['day' => 'j', 'month' => 'n', 'year' => 'Y'][$part]);
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value))) {
            $value = (int) trim($value);
        }

        if (!is_int($value)) {
            throw new InvalidArgumentException("{$method} exige um número inteiro ou DateTimeInterface.");
        }

        [$min, $max] = ['day' => [1, 31], 'month' => [1, 12], 'year' => [1, 9999]][$part];

        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException("{$method}: valor {$value} fora do intervalo {$min}–{$max}.");
        }

        $this->wheres[] = [
            'type'     => 'date_part',
            'part'     => $part,
            'column'   => $this->resolve_where_column($column),
            'operator' => $operator,
            'boolean'  => $this->sanitize_boolean($boolean),
        ];

        $this->bindings[] = $value;

        return $this;
    }

    protected function add_multi_column_where(array $columns, $operator, $value, string $boolean, string $inner, bool $not, string $method): builder
    {
        $columns = array_values($columns);

        if (empty($columns)) {
            throw new InvalidArgumentException("{$method} exige ao menos uma coluna.");
        }

        $query = new static($this->db, $this->table, $this->modelClass);

        foreach ($columns as $column) {
            $query->where($column, $operator, $value, $inner);
        }

        return $this->add_nested_query($query, $boolean, $not);
    }

    /**
     * Turns a builder or Closure into a subquery builder with a table set.
     */
    protected function resolve_subquery($subquery, string $method): builder
    {
        if ($subquery instanceof Closure) {
            $query = new static($this->db, '', \stdClass::class);
            $subquery($query);
            $subquery = $query;
        }

        if (!$subquery instanceof builder) {
            throw new InvalidArgumentException("{$method} exige um builder ou uma Closure.");
        }

        if (trim((string) $subquery->get_table()) === '') {
            throw new InvalidArgumentException("{$method}: defina a tabela da subquery com ->table('Nome').");
        }

        return $subquery;
    }

    /**
     * Copies the subquery bindings (SELECT + WHERE) into the current position.
     */
    protected function merge_subquery_bindings(builder $subquery): void
    {
        foreach ($subquery->get_final_bindings() as $binding) {
            $this->bindings[] = $binding;
        }
    }

    /**
     * Validates and quotes a column name (accepts Table.Column and expression).
     */
    protected function resolve_where_column($column): string
    {
        if ($column instanceof expression) {
            return $column->get_value();
        }

        if (!is_string($column) || trim($column) === '' || trim($column) === '*') {
            throw new InvalidArgumentException('Nome de coluna inválido na condição WHERE.');
        }

        if (preg_match('/\s+as\s+/i', $column)) {
            throw new InvalidArgumentException("Alias não é permitido em condições WHERE: {$column}");
        }

        $sanitized = $this->sanitize_identifier(trim($column));

        if (preg_match('/^(\[\]|``|"")$/', $sanitized) || str_contains($sanitized, '[].') || str_contains($sanitized, '.[]')) {
            throw new InvalidArgumentException("Nome de coluna inválido na condição WHERE: {$column}");
        }

        return $sanitized;
    }

    /**
     * Converts the value into something PDO can bind safely.
     */
    protected function normalize_where_value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof \BackedEnum        => $value->value,
            $value instanceof expression        => throw new InvalidArgumentException('Use where_raw() para expressões SQL brutas.'),
            $value instanceof Stringable        => (string) $value,
            is_bool($value)                     => (int) $value,
            is_array($value), is_object($value) => throw new InvalidArgumentException('Valor de WHERE deve ser escalar (string, número, bool, data).'),
            default                             => $value,
        };
    }

    protected function parse_where_date(mixed $value, string $method): DateTimeInterface
    {
        if ($value instanceof DateTimeInterface) {
            return $value;
        }

        if (is_int($value)) {
            return (new \DateTimeImmutable())->setTimestamp($value);
        }

        if (is_string($value) && trim($value) !== '') {
            $timestamp = strtotime($value);

            if ($timestamp !== false) {
                return (new \DateTimeImmutable())->setTimestamp($timestamp);
            }
        }

        throw new InvalidArgumentException("{$method}: data inválida.");
    }

    /**
     * Comparison operators allowed on dates (no LIKE/IN).
     */
    protected function sanitize_comparison_operator($operator, string $method): string
    {
        $operator = $this->sanitize_operator($operator ?? '=');

        if (!in_array($operator, ['=', '!=', '<>', '>', '<', '>=', '<='], true)) {
            throw new InvalidArgumentException("Operador {$operator} não é suportado em {$method}().");
        }

        return $operator;
    }

    protected function is_boolean_keyword(mixed $value): bool
    {
        return is_string($value) && in_array(strtoupper(trim($value)), ['AND', 'OR'], true);
    }

    protected function is_operator(mixed $value): bool
    {
        return is_string($value) && in_array(strtoupper(trim($value)), $this->allowed_operators(), true);
    }
}
