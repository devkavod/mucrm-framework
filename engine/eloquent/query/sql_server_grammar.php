<?php

namespace MUCRM\engine\eloquent\query;

use MUCRM\engine\eloquent\builder;

/**
 * SQL Server grammar.
 *
 * Compiles SQL queries for SQL Server 2005/2008.
 *
 * How it differs from the generic grammar:
 *
 * 1) Identifiers escaped with brackets:  [column], [table]
 *
 * 2) Three ways to compile a SELECT:
 *    - No limit/offset  → plain SELECT
 *    - Limit, no offset → SELECT TOP N ...
 *    - Limit AND offset → subquery with ROW_NUMBER() OVER (ORDER BY ...)
 *      (works on SQL Server 2008; avoids OFFSET/FETCH NEXT from 2012+)
 *
 * 3) Pessimistic lock through a table hint:
 *    SELECT [col] FROM [table] WITH (UPDLOCK, ROWLOCK) WHERE ...
 *    The hint goes after FROM, before the JOINs and WHERE.
 *    Not compatible with ROW_NUMBER() pagination — throws \Exception.
 */
class sql_server_grammar extends grammar
{
    // Identifiers

    /**
     * Wraps an identifier in brackets for SQL Server.
     * The asterisk (*) is kept unescaped (used in SELECT *).
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '[' . str_replace(']', ']]', $value) . ']';
    }

    /**
     * Builds the full SELECT for SQL Server 2008.
     *
     * Three cases:
     *
     * 1) No limit and no offset → plain SELECT (the base grammar's default).
     *
     * 2) Limit, no offset  → SELECT TOP N ...
     *    Used by first()/take() without pagination.
     *
     * 3) Limit AND offset (including 0) → subquery with ROW_NUMBER() OVER (ORDER BY ...)
     *    works on SQL Server 2005/2008 (it does not use OFFSET/FETCH NEXT, which
     *    only exists from SQL Server 2012 on).
     *    Page 1 also uses ROW_NUMBER() so its order matches the other pages.
     */
    public function compile_select(builder $query): string
    {
        $limit  = $query->get_limit();
        $offset = $query->get_offset();

        // Case 3 — real pagination with ROW_NUMBER()
        // Includes offset = 0 (page 1). TOP and ROW_NUMBER() can break ties in
        // the same ORDER BY differently and repeat or skip rows.
        if ($limit !== null && $limit > 0 && $offset !== null && $offset >= 0) {

            // lock_for_update() is incompatible with a ROW_NUMBER() subquery on SQL Server 2008.
            // The WITH (UPDLOCK, ROWLOCK) hint cannot be applied inside a subquery.
            if ($query->useLock) {
                throw new \Exception(
                    'lockForUpdate() não é compatível com paginate() no SQL Server 2008. ' .
                    'Utilize lockForUpdate() apenas com first() ou get() sem offset.'
                );
            }

            return $this->compile_row_number_select($query);
        }

        // Cases 1 and 2 — a normal query (TOP N is embedded in compile_columns)
        return $this->compile_base_select($query) . $this->compile_limit_offset($query);
    }

    /**
     * Overrides the base grammar's compile_base_select to inject the lock hint
     * WITH (UPDLOCK, ROWLOCK) right after the table name in FROM, which is the
     * right place on SQL Server. Appending it at the end of the SQL would be invalid.
     *
     * SQL with the lock:
     *   SELECT [col] FROM [table] WITH (UPDLOCK, ROWLOCK) WHERE ...
     *
     * SQL without the lock:
     *   SELECT [col] FROM [table] WHERE ...
     */
    protected function compile_base_select(builder $query): string
    {
        $sql = $this->compile_columns($query);
        $sql .= ' FROM ' . $this->wrap($query->get_table());

        // SQL Server lock hint: AFTER FROM table, BEFORE JOINs and WHERE
        if ($query->useLock) {
            $sql .= ' WITH (UPDLOCK, ROWLOCK)';
        }

        if (!empty($query->get_joins())) {
            $sql .= ' ' . implode(' ', $query->get_joins());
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
     * Paginates with ROW_NUMBER() OVER (ORDER BY ...) for SQL Server 2008.
     *
     * Generated SQL (example: page 2, 10 per page → offset=10, limit=10):
     *
     *   SELECT [col1], [col2]
     *   FROM (
     *       SELECT [col1], [col2],
     *              ROW_NUMBER() OVER (ORDER BY [id] ASC) AS [__row_num__]
     *       FROM [table]
     *       [LEFT JOIN ...]
     *       WHERE ...
     *       GROUP BY ...
     *   ) AS [__paged__]
     *   WHERE [__row_num__] BETWEEN 11 AND 20
     *
     * Notes:
     *  - The outer ORDER BY moves inside OVER() and does not appear on the
     *    outer query, which avoids SQL Server errors about ORDER BY in subqueries.
     *  - With no ORDER BY, it falls back to (SELECT NULL)
     *    (ROW_NUMBER() requires an ORDER BY).
     *  - rowStart = offset + 1, rowEnd = offset + limit.
     *  - The [__row_num__] alias is generic enough not to collide with
     *    real business columns.
     */
    protected function compile_row_number_select(builder $query): string
    {
        $limit  = $query->get_limit();
        $offset = $query->get_offset();

        $rowStart = $offset + 1;
        $rowEnd   = $offset + $limit;

        // Columns already sanitized/wrapped by sanitize_identifier() — do not call wrap() again.
        $outerColumns = implode(', ', $query->get_columns());

        // DISTINCT with ROW_NUMBER() does not work: each row number is unique and
        // DISTINCT discards nothing. Grouping by the same columns gives the same
        // result, and ROW_NUMBER() is computed after the GROUP BY.
        $group = $query->get_group();

        if ($query->is_distinct()) {
            $group = $this->distinct_as_group_by($query);
        }

        // Inner subquery columns: the same ones plus ROW_NUMBER() as an extra column
        $innerColumns = $outerColumns
            . ', ROW_NUMBER() OVER (ORDER BY '
            . $this->compile_order_raw($query)
            . ') AS [__row_num__]';

        // Inner subquery: no outer ORDER BY here (it is already in OVER()) and no LIMIT/OFFSET.
        $inner = "SELECT {$innerColumns}";
        $inner .= " FROM " . $this->wrap($query->get_table());

        if (!empty($query->get_joins())) {
            $inner .= " " . implode(" ", $query->get_joins());
        }

        $inner .= $this->compile_wheres($query);
        $inner .= $group;
        $inner .= $this->compile_having($query);

        // Outer query — ORDER BY __row_num__ keeps the same order as OVER()
        // (SQL Server does not preserve subquery order without an ORDER BY on the outer query).
        $sql = "SELECT {$outerColumns}";
        $sql .= " FROM ({$inner}) AS [__paged__]";
        $sql .= " WHERE [__row_num__] BETWEEN {$rowStart} AND {$rowEnd}";
        $sql .= " ORDER BY [__row_num__] ASC";

        return $sql;
    }

    /**
     * Builds the SELECT column list.
     *
     * The columns in $query->get_columns() were already processed by sanitize_identifier()
     * when select() was called, so they already carry the right delimiter
     * ([column] for SQL Server). Do not call wrap() again — that would double-wrap.
     *
     * TOP N is emitted only in case 2 (limit without offset).
     * In case 3 (limit + offset), compile_select never calls this method directly —
     * the subquery in compile_row_number_select builds its own columns.
     */
    /**
     * " GROUP BY col1, col2" using the SELECT columns, so a distinct() can be paginated.
     * Needs plain columns: with * or an expression there is nothing to group by.
     */
    protected function distinct_as_group_by(builder $query): string
    {
        if ($query->get_group() !== '') {
            throw new \LogicException('distinct() com group_by() não pode ser paginado no SQL Server: use só um dos dois.');
        }

        $columns = [];

        foreach ($query->get_columns() as $column) {
            // Drop the alias: "[name] AS [customer]" groups by [name].
            $column = trim(preg_replace('/\s+AS\s+\S+$/i', '', $column));

            if ($column === '*' || str_ends_with($column, '.*') || str_contains($column, '(')) {
                throw new \LogicException('distinct() paginado no SQL Server precisa de colunas simples no select() (sem * nem expressão).');
            }

            $columns[] = $column;
        }

        return ' GROUP BY ' . implode(', ', $columns);
    }

    /**
     * AVG of an integer column on SQL Server returns an integer (AVG of 1 and 2 is 1).
     * Multiplying by 1.0 makes the average come back with decimals on any column.
     */
    public function compile_aggregate(string $function, string $column): string
    {
        if ($function === 'AVG') {
            return "AVG({$column} * 1.0)";
        }

        return parent::compile_aggregate($function, $column);
    }

    /**
     * A multi-row VALUES clause picks one type per column by looking at every
     * row. If one row sends text ('10.50') and another an integer (10), SQL
     * Server tries to convert the text to an integer and fails. Sending everything
     * as text, the conversion happens at insert time, using the column's type.
     */
    public function binds_bulk_values_as_text(): bool
    {
        return true;
    }

    /**
     * SQL Server accepts at most 2100 parameters per statement; 2000 leaves headroom.
     */
    public function max_insert_parameters(): int
    {
        return 2000;
    }

    /**
     * MERGE ... WITH (HOLDLOCK): updates rows that match the key and inserts the rest.
     * HOLDLOCK stops two concurrent writes from inserting the same key.
     * MERGE has to end with a semicolon.
     */
    public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string
    {
        $on = [];

        foreach ($uniqueBy as $column) {
            $on[] = "[mucrm_target].{$column} = [mucrm_source].{$column}";
        }

        $sql = "MERGE {$table} WITH (HOLDLOCK) AS [mucrm_target]"
            . ' USING (VALUES ' . $this->compile_insert_values(count($columns), $rows) . ')'
            . ' AS [mucrm_source] (' . implode(', ', $columns) . ')'
            . ' ON ' . implode(' AND ', $on);

        if ($update !== []) {
            $sets = [];

            foreach ($update as $column) {
                $sets[] = "[mucrm_target].{$column} = [mucrm_source].{$column}";
            }

            $sql .= ' WHEN MATCHED THEN UPDATE SET ' . implode(', ', $sets);
        }

        $values = [];

        foreach ($columns as $column) {
            $values[] = "[mucrm_source].{$column}";
        }

        return $sql . ' WHEN NOT MATCHED THEN INSERT (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ');';
    }

    protected function compile_columns(builder $query): string
    {
        $select = $query->is_distinct() ? 'SELECT DISTINCT ' : 'SELECT ';

        // TOP N: only when there is a limit and no offset (case 2)
        if ($query->get_limit() > 0 && !($query->get_offset() > 0)) {
            $select .= "TOP {$query->get_limit()} ";
        }

        return $select . implode(', ', $query->get_columns());
    }

    /**
     * Always returns an empty string on SQL Server 2008:
     *
     * - Case 1 (no limit): nothing to add.
     * - Case 2 (TOP N, no offset): TOP was already emitted in compile_columns().
     * - Case 3 (pagination): the logic lives in compile_row_number_select()
     *   and compile_select() never calls compile_limit_offset() in that case.
     */
    protected function compile_limit_offset(builder $query): string
    {
        return '';
    }

    /**
     * Uses TOP 1 with WITH (ROWLOCK, UPDLOCK, READPAST).
     */
    public function compile_queue_next_job(bool $filterByQueue = false): string
    {
        return "
        SELECT TOP 1 *
        FROM queue_jobs
        WITH (ROWLOCK, UPDLOCK, READPAST)

        WHERE
        (
            reserved_at IS NULL
            OR reserved_at <= :expired
        )

        AND available_at <= :now
        " . ($filterByQueue ? 'AND queue = :queue' : '') . "

        ORDER BY id ASC
    ";
    }

    /**
     * The SQL Server lock hint is injected right after FROM in compile_base_select().
     * Do not append it at the end of the SQL — that would be invalid on SQL Server.
     * For ROW_NUMBER pagination (offset > 0), the lock is rejected with an exception
     * in compile_select() before it gets here.
     */
    public function compile_lock(builder $query): string
    {
        return '';
    }

    /**
     * SQL Server: CAST(column AS DATE) to compare only the day of datetime columns.
     */
    protected function compile_date_column(string $column): string
    {
        return "CAST({$column} AS DATE)";
    }

    /**
     * SQL Server: DATEPART(day|month|year, column) — available since SQL Server 2005.
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return "DATEPART({$part}, {$column})";
    }

    /**
     * Without the CAST, SQL Server would convert the text column to a number and fail
     * on the first row with a UUID ("Conversion failed when converting").
     */
    public function cast_as_text(string $column): string
    {
        return "CAST({$column} AS NVARCHAR(100))";
    }

    /**
     * SQL Server: LIKE follows the column collation (usually CI_AS, case-insensitive).
     * With $case_sensitive it forces a CS collation on the comparison.
     */
    protected function compile_like(string $column, bool $not, bool $case_sensitive): string
    {
        $operator = $not ? 'NOT LIKE' : 'LIKE';

        if ($case_sensitive) {
            return "{$column} COLLATE Latin1_General_CS_AS {$operator} ?";
        }

        return "{$column} {$operator} ?";
    }
}
