<?php

namespace MUCRM\engine\eloquent\query;

use MUCRM\engine\eloquent\builder;

/**
 * Writes the SQL of the queries. This class has what is equal in all the databases.
 *
 * Each database (MySQL, PostgreSQL, SQL Server) has a class that extends this one and writes
 * what is different.
 *
 * What is here:
 * - compile_select(): the whole SELECT.
 * - compile_base_select(): SELECT + FROM + JOINs + WHERE + GROUP + ORDER.
 * - compile_wheres() / compile_conditions() / compile_where(): the WHERE
 *   (basic, null, in, between, column, date, date_part, like, raw, nested, EXISTS, sub).
 * - compile_date_part() / compile_like(): some databases write these in another way.
 * - compile_order_raw(): only the columns of the ORDER BY, for ROW_NUMBER().
 *
 * What each database writes:
 * - wrap(): the quotes of the names.
 * - compile_columns(): the columns of the SELECT (with TOP N on SQL Server).
 * - compile_limit_offset(): LIMIT/OFFSET, or nothing on SQL Server.
 * - compile_lock(): the lock of the rows that are read (FOR UPDATE / WITH (UPDLOCK)).
 * - compile_queue_next_job(): the SELECT of the next job of the queue.
 */
abstract class grammar
{
    /**
     * Writes the whole SELECT. The limit is written by compile_limit_offset(),
     * which each database has.
     */
    public function compile_select(builder $query): string
    {
        return $this->compile_base_select($query) . $this->compile_limit_offset($query);
    }

    /**
     * Writes the SELECT (columns, FROM, JOINs, WHERE, GROUP BY, ORDER BY) without
     * limit and offset. A database can put it inside a subquery
     * (to use ROW_NUMBER on SQL Server 2008, for example).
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
     * Returns only the columns of the ORDER BY (e.g. "[id] ASC").
     * sql_server_grammar uses it in ROW_NUMBER() OVER (ORDER BY ...).
     * Without an ORDER BY it returns (SELECT NULL), which means "any order",
     * because ROW_NUMBER does not work without one.
     */
    public function compile_order_raw(builder $query): string
    {
        $order = trim($query->get_order());

        if ($order !== '') {
            // Remove the words " ORDER BY " and return only the columns
            return preg_replace('/^\s*ORDER\s+BY\s+/i', '', $order);
        }

        // ROW_NUMBER() requires an ORDER BY: (SELECT NULL) means "any order"
        return '(SELECT NULL)';
    }

    /**
     * Puts a name in the quotes of the database ('*' stays as it is).
     */
    abstract public function wrap(string $value): string;

    /**
     * SELECT of the next available job in queue_jobs. The row is locked, so two workers
     * never take the same job. Uses the parameters :expired and :now.
     *
     * @param bool $filterByQueue true to look at only one queue (parameter :queue).
     */
    abstract public function compile_queue_next_job(bool $filterByQueue = false): string;

    /** The SELECT with its columns. */
    abstract protected function compile_columns(builder $query): string;

    /**
     * The HAVING (starting with " HAVING "), or '' when there are no conditions.
     * The conditions come ready from the builder, with ? in place of the values.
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
     * A calculation on a column: SUM(column), AVG(column), MIN, MAX, COUNT.
     * The column comes already in quotes. SQL Server writes AVG in another way.
     */
    public function compile_aggregate(string $function, string $column): string
    {
        return "{$function}({$column})";
    }

    /**
     * How many ? fit in one INSERT or upsert of many rows. MySQL and PostgreSQL accept
     * 65535; 30000 is well below that and is also accepted by the SQLite of the tests.
     */
    public function max_insert_parameters(): int
    {
        return 30000;
    }

    /**
     * How many rows go in one INSERT or upsert. SQL Server does not accept
     * more than 1000 rows in a VALUES; the others use the same limit so the
     * command does not get too large (MySQL has a maximum size, max_allowed_packet).
     */
    public function max_insert_rows(): int
    {
        return 1000;
    }

    /**
     * true when the values of an INSERT or upsert of many rows must be sent as text.
     * Only SQL Server needs this (see sql_server_grammar).
     */
    public function binds_bulk_values_as_text(): bool
    {
        return false;
    }

    /**
     * "(?, ?), (?, ?)": the ? for $rows rows with $columns columns.
     */
    public function compile_insert_values(int $columns, int $rows): string
    {
        $row = '(' . implode(', ', array_fill(0, $columns, '?')) . ')';

        return implode(', ', array_fill(0, $rows, $row));
    }

    /**
     * INSERT of several rows: INSERT INTO t (a, b) VALUES (?, ?), (?, ?).
     *
     * @param string       $table   Table, already in quotes.
     * @param list<string> $columns Columns, already in quotes.
     */
    public function compile_insert_many(string $table, array $columns, int $rows): string
    {
        return "INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES '
            . $this->compile_insert_values(count($columns), $rows);
    }

    /**
     * Writes many rows; the ones that already exist (same unique key) are updated.
     *
     * @param string       $table    Table, already in quotes.
     * @param list<string> $columns  Columns of each row, already in quotes.
     * @param int          $rows     How many rows go in the statement.
     * @param list<string> $uniqueBy Columns of the unique key, already in quotes.
     * @param list<string> $update   Columns updated when the row exists (may be empty).
     */
    abstract public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string;

    /** The LIMIT and OFFSET, or '' when the query has none. */
    abstract protected function compile_limit_offset(builder $query): string;

    /** Does the command of compile_insert_get_id() return the generated key as a row? */
    public function insert_returns_id(): bool
    {
        return false;
    }

    /**
     * INSERT that also returns the generated key. MySQL needs nothing more: its lastInsertId()
     * is the key of this INSERT, even when a trigger writes in another table.
     */
    public function compile_insert_get_id(string $insert): string
    {
        return $insert;
    }

    /** true or false in the format that this database accepts. */
    public function boolean_value(bool $value): int|string
    {
        return (int) $value;
    }

    /** Format used to send a date in a WHERE. */
    public function date_format(): string
    {
        return 'Y-m-d H:i:s';
    }

    /** SELECT that returns one row when the table (1st ?) has the column (2nd ?). */
    public function compile_column_exists(): string
    {
        return 'SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?';
    }

    /**
     * How many values where_in() can send with ?. In a longer list, the simple values are
     * written in the SQL. null = no limit (MySQL and PostgreSQL).
     */
    public function max_in_parameters(): ?int
    {
        return null;
    }

    /** The value as it is written in the SQL of a long where_in(), or null when it must go with a ?. */
    public function in_literal(mixed $value): ?string
    {
        return null;
    }

    /**
     * SQL that reads a value inside a JSON column, as text.
     *
     * @param string       $column Column already quoted.
     * @param list<string> $path   Names from the outside in; a number is a position in a list.
     */
    abstract public function compile_json_path(string $column, array $path): string;

    /** SQL that turns the text read from the JSON into a number, or NULL when it is not one. */
    abstract public function compile_json_number(string $expression): string;

    /** Path in the format of MySQL and SQL Server: $."address"."city", $."tags"[0]. */
    protected function json_path_literal(array $path): string
    {
        $literal = '$';

        foreach ($path as $key) {
            $literal .= ctype_digit($key) ? "[{$key}]" : ".\"{$key}\"";
        }

        return "'{$literal}'";
    }

    /**
     * The part of the SELECT that locks the rows until the end of the transaction.
     *
     * Used by get(). Each database writes it
     * in its own way:
     *   - SQL Server: WITH (UPDLOCK, ROWLOCK)
     *   - MySQL:      FOR UPDATE
     *
     * Returns an empty text when lock_for_update() was not called.
     */
    abstract public function compile_lock(builder $query): string;

    /**
     * The whole WHERE (starting with " WHERE ").
     */
    public function compile_wheres(builder $query): string
    {
        // The global scopes (the company, for example) come first, each one in
        // parentheses. The query's own conditions come after, also in parentheses, so
        // an OR in them does not bring rows from outside the scope.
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

        // Soft delete: for the same reason, the query's conditions go in
        // parentheses before deleted_at IS NULL.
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
     * Only the conditions (without " WHERE "), in order and with the
     * AND/OR of each one. Also used for the groups in parentheses.
     */
    public function compile_conditions(builder $query): string
    {
        return $this->compile_where_list($query->get_wheres());
    }

    /**
     * Joins a list of conditions with the AND/OR of each one.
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
     * Turns one condition into SQL. The value never goes into the text: there is a ? in
     * its place, and the builder already has the value.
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
                $placeholders = implode(', ', $where['literals'] ?? array_fill(0, count($where['values']), '?'));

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
     * Only the date of a column that also has the time.
     * MySQL and PostgreSQL use DATE(); SQL Server uses CAST.
     */
    protected function compile_date_column(string $column): string
    {
        return "DATE({$column})";
    }

    /**
     * The day, month, or year of a date column.
     * Default (MySQL): DAY(col), MONTH(col), YEAR(col).
     *
     * @param string $part   day | month | year
     * @param string $column Column already in quotes (see resolve_where_column()).
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return strtoupper($part) . "({$column})";
    }

    /**
     * The column converted to text, to compare it with a text column (the owner's key and the
     * id of a polymorphic relation). MySQL does not need it: it already compares text
     * with a number, and a CAST could give the error "Illegal mix of collations".
     */
    public function cast_as_text(string $column): string
    {
        return $column;
    }

    /**
     * Writes LIKE / NOT LIKE.
     * Default (MySQL): the column's collation (comparison rules) says if 'a' and 'A' are equal;
     * with $case_sensitive they are different (CAST ... AS BINARY).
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
