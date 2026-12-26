<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\query\expression;

/**
 * Trait builds_queries
 *
 * The parts of the query besides the WHERE: JOIN, LEFT JOIN, GROUP BY, ORDER BY,
 * LIMIT and OFFSET, plus the versions that receive SQL (join_raw, group_by_raw...).
 * The WHERE conditions are in {@see builds_wheres}.
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 *
 * Inherited from builder:
 * @property array        $wheres    WHERE conditions registered on the query.
 * @property array        $bindings  Values that go in place of each ?.
 * @property array        $joins     Registered JOIN clauses (INNER, LEFT).
 * @property array        $joinBindings Values of the ? in the JOINs (join_raw / left_join_raw).
 * @property array        $columns   SELECT columns.
 * @property string       $order     ORDER BY already in SQL (each call adds a column).
 * @property string       $group     GROUP BY already in SQL.
 * @property int|null     $limit     Maximum number of rows returned.
 * @property int|null     $offset    How many rows to skip (pagination).
 * @property string       $table     Main table of the query.
 * @property string       $modelClass Model class created for each row.
 * @property mixed        $db        PDO connection.
 * @property \MUCRM\engine\eloquent\query\grammar $grammar Writes the SQL in the way of the current database.
 */
trait builds_queries
{
    use sanitize_identifier;
    use builds_wheres;
    use queries_relationships;

    /**
     * Adds an INNER JOIN: only rows with a match in the other table are returned.
     *
     * A table or column given as text is quoted safely (a new name with AS and COLLATE are
     * accepted). To use a piece of SQL as it is, pass raw():
     *
     *   ->join('departments', 'departments.name', '=', 'employees.department_name COLLATE DATABASE_DEFAULT')
     *   → INNER JOIN [departments] ON [departments].[name] = [employees].[department_name] COLLATE DATABASE_DEFAULT
     *
     *   ->join('departments', 'departments.name', '=', raw('UPPER([employees].[department_name])'))
     *   → INNER JOIN [departments] ON [departments].[name] = UPPER([employees].[department_name])
     *
     * @param string|expression $table The table to join.
     * @param string|expression $first The first column in the comparison (e.g. 'users.id').
     * @param string $operator The comparison operator (e.g. '=').
     * @param string|expression $second The second column in the comparison (e.g. 'posts.user_id').
     * @return builder
     */
    public function join($table, $first, string $operator, $second): self
    {
        return $this->add_join('INNER JOIN', $table, $first, $operator, $second);
    }

    /**
     * Adds a LEFT JOIN: rows without a match in the other table are returned too.
     *
     * Same rules as join(): text is quoted safely, raw() goes in as it is.
     *
     * @param string|expression $table The table to left-join.
     * @param string|expression $first The first column in the comparison.
     * @param string $operator The comparison operator.
     * @param string|expression $second The second column in the comparison.
     * @return builder
     */
    public function left_join($table, $first, string $operator, $second): self
    {
        return $this->add_join('LEFT JOIN', $table, $first, $operator, $second);
    }

    /**
     * INNER JOIN with the ON condition written in SQL.
     *
     * The table is still quoted safely; the ON goes in as it is. Put a ? in place of each value
     * and the values in $bindings: never join them into the text.
     *
     *   ->join_raw('project_members', '[project_members].[email] = [employees].[email] COLLATE DATABASE_DEFAULT AND [project_members].[active] = ?', [1])
     *   → INNER JOIN [project_members] ON [project_members].[email] = [employees].[email] COLLATE DATABASE_DEFAULT AND [project_members].[active] = ?
     *
     * @param string|expression $table The table to join (it may have a short name: 'departments as d').
     * @param string $on ON condition in SQL, with ? in place of the values.
     * @param array $bindings Values for the ? in the ON clause, in order.
     * @return builder
     */
    public function join_raw($table, string $on, array $bindings = []): self
    {
        return $this->add_raw_join('INNER JOIN', $table, $on, $bindings);
    }

    /**
     * LEFT JOIN with the ON condition written in SQL. Same rules as join_raw().
     *
     *   ->left_join_raw('departments', '[departments].[name] = [employees].[department_name] COLLATE DATABASE_DEFAULT')
     *
     * @param string|expression $table
     * @param string $on
     * @param array $bindings
     * @return builder
     */
    public function left_join_raw($table, string $on, array $bindings = []): self
    {
        return $this->add_raw_join('LEFT JOIN', $table, $on, $bindings);
    }

    /**
     * Builds "TYPE JOIN table ON first operator second".
     */
    protected function add_join(string $type, $table, $first, string $operator, $second): self
    {
        $table    = $this->join_part($table);
        $first    = $this->join_part($first);
        $second   = $this->join_part($second);
        $operator = $this->sanitize_operator($operator);

        $this->joins[] = "{$type} {$table} ON {$first} {$operator} {$second}";

        return $this;
    }

    /**
     * Builds "TYPE JOIN table ON <sql>" and keeps the values of the ON.
     */
    protected function add_raw_join(string $type, $table, string $on, array $bindings): self
    {
        if (trim($on) === '') {
            throw new \InvalidArgumentException('A condição ON do JOIN não pode ser vazia.');
        }

        $this->joins[] = "{$type} " . $this->join_part($table) . " ON {$on}";

        foreach ($bindings as $binding) {
            $this->joinBindings[] = $binding;
        }

        return $this;
    }

    /**
     * Table or column of a JOIN: raw() goes in as it is, text is quoted safely.
     */
    protected function join_part($value): string
    {
        if ($value instanceof expression) {
            return $value->get_value();
        }

        return $this->sanitize_identifier(trim((string) $value));
    }

    /**
     * Groups the query results by one or more columns (GROUP BY).
     *
     * @param string|array $columns Column name or names to group by. An array, a comma-separated string, or several arguments.
     * @return builder
     */
    public function group_by($columns): self
    {
        // Names separated by commas become an array
        if (is_string($columns) && str_contains($columns, ',')) {
            $columns = explode(',', $columns);
        }

        $columns     = is_array($columns) ? $columns : func_get_args();
        $finalGroups = [];

        foreach ($columns as $column) {
            if ($column instanceof \MUCRM\engine\eloquent\query\expression) {
                $finalGroups[] = $column->get_value();
            } else {
                $finalGroups[] = $this->sanitize_identifier(trim((string) $column));
            }
        }

        // Join the names again, separated by commas
        $this->group = " GROUP BY " . implode(", ", $finalGroups);

        return $this;
    }

    /**
     * GROUP BY written in SQL. It goes in as it is: never use user input in it.
     *
     * @param string $expression E.g. "DATE(created_at)" or "CONVERT(varchar(10), created_at, 120)"
     * @return builder
     */
    public function group_by_raw(string $expression): self
    {
        $this->group = " GROUP BY {$expression}";

        return $this;
    }

    /**
     * Sets the result order (ORDER BY).
     *
     * Each call adds one more column:
     *   ->order_by('name')->order_by('id', 'DESC')
     *   → ORDER BY [name] ASC, [id] DESC
     *
     * Also accepts {@see \MUCRM\engine\eloquent\query\expression} (raw()) to order by a piece of SQL.
     *
     * @param string|\MUCRM\engine\eloquent\query\expression $column Column name to sort by.
     * @param string $direction Sort direction ('ASC' or 'DESC').
     * @return builder
     */
    public function order_by($column, string $direction = 'ASC'): self
    {
        if ($column instanceof \MUCRM\engine\eloquent\query\expression) {
            $column = $column->get_value();
        } else {
            $column = $this->sanitize_identifier((string) $column);
        }

        $direction = in_array(strtoupper($direction), ['ASC', 'DESC'])
            ? strtoupper($direction)
            : 'ASC';

        if (empty($this->order)) {
            $this->order = " ORDER BY {$column} {$direction}";
        } else {
            // There is already an ORDER BY: add the new column after a comma
            $this->order .= ", {$column} {$direction}";
        }

        return $this;
    }

    /**
     * ORDER BY written in SQL. It goes in as it is: never use user input in it.
     *
     * @param string $expression
     * @param string $direction
     * @return builder
     */
    public function order_by_raw(string $expression, string $direction = 'ASC'): self
    {
        return $this->order_by(new \MUCRM\engine\eloquent\query\expression($expression), $direction);
    }

    /**
     * The same as order_by($column, 'ASC'): smallest first.
     *
     * @param string $column
     * @return builder
     */
    public function asc(string $column): self
    {
        return $this->order_by($column, 'ASC');
    }

    /**
     * The same as order_by($column, 'DESC'): largest first.
     *
     * @param string $column
     * @return builder
     */
    public function desc(string $column): self
    {
        return $this->order_by($column, 'DESC');
    }

    /**
     * Limits how many rows are returned (LIMIT).
     *
     * @param int $value Maximum number of rows.
     * @return builder
     */
    public function limit(int $value): self
    {
        $this->limit = (int) $value;

        return $this;
    }

    /**
     * Skips the first rows of the result (OFFSET). Used in pagination.
     *
     * @param int $value How many rows to skip before returning results.
     * @return builder
     */
    public function offset(int $value): self
    {
        $this->offset = (int) $value;

        return $this;
    }

    /**
     * Returns the SQL of the query, without running it.
     *
     * @return string The SQL, with ? in place of the values.
     */
    public function to_sql(): string
    {
        return $this->grammar->compile_select($this) . $this->grammar->compile_lock($this);
    }

    /**
     * Returns the values of the query, in the order of the ?.
     *
     * @return array
     */
    public function get_bindings(): array
    {
        return $this->bindings;
    }

}
