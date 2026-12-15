<?php

namespace MUCRM\engine\eloquent\query;

use MUCRM\engine\eloquent\builder;

/**
 * Shared SQL compilation for every database the engine supports.
 *
 * Each concrete database (SQL Server, MySQL) extends this class and implements
 * the abstract methods that define its syntax.
 *
 * Methods shared by every database:
 * - compile_select(): compiles the full SELECT.
 * - compile_base_select(): builds SELECT + FROM + JOINs + WHERE + GROUP + ORDER.
 * - compile_wheres() / compile_conditions() / compile_where(): the WHERE clause
 *   (basic, null, in, between, column, date, date_part, like, raw, nested, EXISTS, sub).
 * - compile_date_part() / compile_like(): hooks each driver overrides.
 * - compile_order_raw(): pulls the bare ORDER BY expression for ROW_NUMBER().
 *
 * Methods each grammar implements:
 * - wrap(): escapes identifiers with that database's delimiter.
 * - compile_columns(): builds the SELECT column list (with TOP N on SQL Server).
 * - compile_limit_offset(): LIMIT/OFFSET for MySQL, or empty for SQL Server.
 * - compile_lock(): the pessimistic lock clause (FOR UPDATE / WITH (UPDLOCK)).
 * - compile_queue_next_job(): native SQL that fetches the next queue job.
 */
abstract class grammar
{
    /**
     * Builds the full SELECT, leaving limit/offset to each grammar's
     * compile_limit_offset().
     */
    public function compile_select(builder $query): string
    {
        return $this->compile_base_select($query) . $this->compile_limit_offset($query);
    }

    /**
     * Builds the base SELECT (columns, FROM, JOINs, WHERE, GROUP BY, ORDER BY)
     * without limit/offset. Subclasses reuse it when they need to wrap this
     * query in a subquery (ROW_NUMBER on SQL Server 2008, for example).
     */
    protected function compile_base_select(builder $query): string
    {
        $sql = $this->compile_columns($query);
        $sql .= " FROM " . $this->wrap($query->get_table());

        if (!empty($query->get_joins())) {
            $sql .= " " . implode(" ", $query->get_joins());
        }

        $sql .= $this->compile_wheres($query);

        if ($query->get_group()) {
            $sql .= $query->get_group();
        }

        $sql .= $this->compile_having($query);

        if ($query->get_order()) {
            $sql .= $query->get_order();
        }

        return $sql;
    }

    /**
     * Returns only the ORDER BY expression, with no leading space (e.g. "ORDER BY [id] ASC").
     * sql_server_grammar uses it to build ROW_NUMBER() OVER (ORDER BY ...).
     * With no ORDER BY, it falls back to (SELECT NULL) so SQL Server 2008 still
     * works (ROW_NUMBER requires an ORDER BY).
     */
    public function compile_order_raw(builder $query): string
    {
        $order = trim($query->get_order());

        if ($order !== '') {
            // Drop the " ORDER BY " prefix and return just the expression
            return preg_replace('/^\s*ORDER\s+BY\s+/i', '', $order);
        }

        // Fallback: ROW_NUMBER() requires ORDER BY — (SELECT NULL) is a neutral order
        return '(SELECT NULL)';
    }

    /**
     * Wraps an identifier with the database delimiter ('*' is left alone).
     */
    abstract public function wrap(string $value): string;

    /**
     * SELECT for the next available job in queue_jobs, locked so two workers
     * cannot take the same job. Uses the named parameters :expired and :now.
     *
     * @param bool $filterByQueue Restricts to one queue (named parameter :queue).
     */
    abstract public function compile_queue_next_job(bool $filterByQueue = false): string;

    abstract protected function compile_columns(builder $query): string;

    /**
     * HAVING clause (with the " HAVING " prefix), or '' when there are no conditions.
     * Each condition is already built by the builder, with ? in place of the values.
     */
    public function compile_having(builder $query): string
    {
        $sql = '';

        foreach ($query->get_havings() as $index => $having) {
            $lead = $index === 0 ? '' : ' ' . $having['boolean'] . ' ';
            $sql .= $lead . $having['sql'];
        }

        return $sql === '' ? '' : ' HAVING ' . $sql;
    }

    /**
     * Start of the SELECT: "SELECT " or "SELECT DISTINCT ".
     */
    protected function select_keyword(builder $query): string
    {
        return $query->is_distinct() ? 'SELECT DISTINCT ' : 'SELECT ';
    }

    /**
     * Aggregate expression: SUM(column), AVG(column), MIN, MAX, COUNT.
     * The column arrives already escaped. SQL Server overrides AVG.
     */
    public function compile_aggregate(string $function, string $column): string
    {
        return "{$function}({$column})";
    }

    /**
     * How many ? fit in one bulk INSERT/upsert. MySQL and PostgreSQL accept
     * 65535; 30000 leaves headroom and also fits the SQLite used in tests.
     */
    public function max_insert_parameters(): int
    {
        return 30000;
    }

    /**
     * How many rows go in one bulk INSERT/upsert. SQL Server will not
     * accept more than 1000 rows in a VALUES clause; the other databases use the
     * same cap so the statement does not grow too large (MySQL's max_allowed_packet).
     */
    public function max_insert_rows(): int
    {
        return 1000;
    }

    /**
     * True when bulk INSERT/upsert values must be sent as text.
     * Only SQL Server needs this (see sql_server_grammar).
     */
    public function binds_bulk_values_as_text(): bool
    {
        return false;
    }

    /**
     * "(?, ?), (?, ?)": placeholders for $rows rows with $columns columns.
     */
    public function compile_insert_values(int $columns, int $rows): string
    {
        $row = '(' . implode(', ', array_fill(0, $columns, '?')) . ')';

        return implode(', ', array_fill(0, $rows, $row));
    }

    /**
     * Multi-row INSERT: INSERT INTO t (a, b) VALUES (?, ?), (?, ?).
     *
     * @param string       $table   Table, already escaped.
     * @param list<string> $columns Columns, already escaped.
     */
    public function compile_insert_many(string $table, array $columns, int $rows): string
    {
        return "INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES '
            . $this->compile_insert_values(count($columns), $rows);
    }

    /**
     * Writes many rows, updating the ones that already exist by unique key.
     *
     * @param string       $table    Table, already escaped.
     * @param list<string> $columns  Columns of each row, already escaped.
     * @param int          $rows     How many rows go in the statement.
     * @param list<string> $uniqueBy Unique-key columns, already escaped.
     * @param list<string> $update   Columns updated when the row exists (may be empty).
     */
    abstract public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string;

    abstract protected function compile_limit_offset(builder $query): string;

    /**
     * Compiles the pessimistic lock clause at the end of a SELECT.
     *
     * get() calls this after compile_select() and appends the lock
     * syntax of each database:
     *   - SQL Server: WITH (UPDLOCK, ROWLOCK)
     *   - MySQL:      FOR UPDATE
     *
     * Returns an empty string when useLock is false.
     */
    abstract public function compile_lock(builder $query): string;

    /**
     * Compiles the full WHERE clause (with the " WHERE " prefix).
     */
    public function compile_wheres(builder $query): string
    {
        // Global scopes (the company, for example) sit at the front of the conditions,
        // each in parentheses; the query's own conditions follow, also in
        // parentheses, so an OR among them cannot slip past the scope.
        $scopes = [];
        $user   = [];

        foreach ($query->get_wheres() as $where) {
            if (isset($where['scope'])) {
                $scopes[] = $this->compile_where($where);
            } else {
                $user[] = $where;
            }
        }

        $conditions = $this->compile_where_list($user);

        if ($scopes !== []) {
            $fixed      = implode(' AND ', $scopes);
            $conditions = $conditions === '' ? $fixed : "{$fixed} AND ({$conditions})";
        }

        // Soft delete: for the same reason, the user's conditions go in
        // parentheses before the deleted_at IS NULL filter.
        $softDelete = $query->soft_delete_condition();

        if ($softDelete !== '') {
            $conditions = match (true) {
                $conditions === '' => $softDelete,
                $scopes !== []     => "{$conditions} AND {$softDelete}",
                default            => "({$conditions}) AND {$softDelete}",
            };
        }

        return $conditions === '' ? '' : ' WHERE ' . $conditions;
    }

    /**
     * Compiles only the conditions (no " WHERE "), keeping the order and the
     * AND/OR connector of each entry. Nested groups use this too.
     */
    public function compile_conditions(builder $query): string
    {
        return $this->compile_where_list($query->get_wheres());
    }

    /**
     * Joins a list of conditions with each one's AND/OR connector.
     */
    protected function compile_where_list(array $wheres): string
    {
        $sql = '';

        foreach (array_values($wheres) as $index => $where) {
            $boolean = strtoupper((string) ($where['boolean'] ?? 'AND')) === 'OR' ? 'OR' : 'AND';
            $lead    = $index === 0 ? '' : " {$boolean} ";

            $sql .= $lead . $this->compile_where($where);
        }

        return $sql;
    }

    /**
     * Turns one $wheres entry into SQL. Values are never concatenated:
     * each one becomes a placeholder (?) whose binding the builder already stacked.
     */
    protected function compile_where(array $where): string
    {
        $not = !empty($where['not']) ? 'NOT ' : '';

        switch ($where['type']) {
            case 'nested':
                return "{$not}(" . $where['query']->compile_wheres_raw() . ')';

            case 'null':
                return "{$where['column']} IS {$not}NULL";

            case 'in':
                $placeholders = implode(', ', array_fill(0, count($where['values']), '?'));

                return "{$where['column']} {$not}IN ({$placeholders})";

            case 'between':
                return "{$where['column']} {$not}BETWEEN ? AND ?";

            case 'column':
                $operator = $where['operator'] ?? '=';
                $first    = empty($where['first_as_text']) ? $where['first'] : $this->cast_as_text($where['first']);

                return "{$first} {$operator} {$where['second']}";

            case 'date':
                return $this->compile_date_column($where['column']) . " {$where['operator']} ?";

            case 'date_part':
                return $this->compile_date_part($where['part'], $where['column']) . " {$where['operator']} ?";

            case 'like':
                return $this->compile_like($where['column'], !empty($where['not']), !empty($where['case_sensitive']));

            case 'raw':
                return $where['sql'];

            case 'Exists':
            case 'NotExists':
                $prefix = $where['type'] === 'NotExists' ? 'NOT ' : '';

                return "{$prefix}EXISTS (" . $where['query']->to_sql() . ')';

            case 'sub':
                return "{$where['column']} {$where['operator']} (" . $where['query']->to_sql() . ')';

            default:
                return "{$where['column']} {$where['operator']} ?";
        }
    }

    /**
     * Extracts only the DATE part of a datetime column.
     * MySQL and PostgreSQL use DATE(); SQL Server overrides it with CAST.
     */
    protected function compile_date_column(string $column): string
    {
        return "DATE({$column})";
    }

    /**
     * Extracts the day, month, or year of a datetime column.
     * Default (MySQL): DAY(col), MONTH(col), YEAR(col).
     *
     * @param string $part   day | month | year
     * @param string $column Column already handled by resolve_where_column().
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return strtoupper($part) . "({$column})";
    }

    /**
     * Column cast to text, so it can be compared with a text column (the owner's
     * key against a polymorphic id). MySQL: no cast — it already compares text
     * with a number, and a CAST would pull in the connection collation ("Illegal mix of collations").
     */
    public function cast_as_text(string $column): string
    {
        return $column;
    }

    /**
     * Compiles LIKE / NOT LIKE.
     * Default (MySQL): case-insensitive matching uses the column collation;
     * case-sensitive matching compares in binary (CAST ... AS BINARY).
     */
    protected function compile_like(string $column, bool $not, bool $case_sensitive): string
    {
        $operator = $not ? 'NOT LIKE' : 'LIKE';

        if ($case_sensitive) {
            return "CAST({$column} AS BINARY) {$operator} CAST(? AS BINARY)";
        }

        return "{$column} {$operator} ?";
    }
}
