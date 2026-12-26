<?php

namespace MUCRM\engine\eloquent\query;

use MUCRM\engine\eloquent\builder;

/**
 * Writes the SQL of the queries for SQL Server 2008 and newer.
 *
 * What is different here:
 *
 * 1) Names in brackets: [column], [table]
 *
 * 2) Three ways to write a SELECT:
 *    - Without limit and offset → normal SELECT
 *    - With limit, no offset    → SELECT TOP N ...
 *    - With limit AND offset    → subquery with ROW_NUMBER() OVER (ORDER BY ...),
 *      because OFFSET/FETCH NEXT only exists since SQL Server 2012
 *
 * 3) Lock of the rows that are read, written after the table name:
 *    SELECT [col] FROM [table] WITH (UPDLOCK, ROWLOCK) WHERE ...
 *    It goes after the FROM, before the JOINs and WHERE.
 *    It does not work together with ROW_NUMBER() pagination: throws \Exception.
 */
class sql_server_grammar extends grammar
{
    // Names

    /**
     * Puts a name in brackets.
     * The asterisk (*) stays as it is (SELECT *).
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '[' . str_replace(']', ']]', $value) . ']';
    }

    /**
     * Writes the whole SELECT, in a way that also works on SQL Server 2008.
     *
     * There are three cases:
     *
     * 1) Without limit and offset → normal SELECT, as in the other databases.
     *
     * 2) With limit, without offset → SELECT TOP N ...
     *    Used by first() and limit().
     *
     * 3) With limit AND offset (even 0) → subquery with ROW_NUMBER() OVER (ORDER BY ...),
     *    because OFFSET/FETCH NEXT only
     *    exists since SQL Server 2012.
     *    Page 1 also uses it, so its order is the same as in the other pages.
     */
    public function compile_select(builder $query): string
    {
        $limit  = $query->get_limit();
        $offset = $query->get_offset();

        // Case 3: pagination with ROW_NUMBER(). Page 1 (offset = 0) is included, because
        // TOP and ROW_NUMBER() may order rows with equal values in different ways,
        // and some would repeat or be missing between pages.
        // An offset without a limit also needs the row number.
        if ($offset !== null && ($limit === null ? $offset > 0 : $limit > 0 && $offset >= 0)) {

            // lock_for_update() does not work here: SQL Server does not accept
            // WITH (UPDLOCK, ROWLOCK) in this subquery.
            if ($query->useLock) {
                throw new \Exception(
                    'lockForUpdate() não é compatível com paginate() no SQL Server 2008. ' .
                    'Utilize lockForUpdate() apenas com first() ou get() sem offset.'
                );
            }

            return $this->compile_row_number_select($query);
        }

        // Cases 1 and 2: normal query (TOP N is written in compile_columns)
        return $this->compile_base_select($query) . $this->compile_limit_offset($query);
    }

    /**
     * The same SELECT as in the other databases, with the lock
     * WITH (UPDLOCK, ROWLOCK) right after the table name, which is where SQL Server
     * accepts it. At the end of the SQL it would be an error.
     *
     * With the lock:
     *   SELECT [col] FROM [table] WITH (UPDLOCK, ROWLOCK) WHERE ...
     *
     * Without the lock:
     *   SELECT [col] FROM [table] WHERE ...
     */
    protected function compile_base_select(builder $query): string
    {
        $sql = $this->compile_columns($query);
        $sql .= ' FROM ' . $this->wrap($query->get_table());

        // The lock goes AFTER the table name and BEFORE the JOINs and WHERE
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
     * Pagination with ROW_NUMBER(): numbers the rows and gets only the ones of the page.
     *
     * SQL produced (example: page 2, 10 per page → offset=10, limit=10):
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
     *  - The ORDER BY goes inside OVER(), because SQL Server does not accept it
     *    in a subquery.
     *  - Without an ORDER BY, uses (SELECT NULL), which means "any order"
     *    (ROW_NUMBER() requires an ORDER BY).
     *  - First row of the page = offset + 1; last row = offset + limit.
     *  - The name [__row_num__] was chosen so it is never equal to
     *    a real column.
     */
    protected function compile_row_number_select(builder $query): string
    {
        $limit  = $query->get_limit();
        $offset = $query->get_offset();

        $rowStart = $offset + 1;
        $rows     = $limit === null ? ">= {$rowStart}" : "BETWEEN {$rowStart} AND " . ($offset + $limit);

        // The columns already come in brackets from sanitize_identifier(): do not call wrap() again.
        [$selected, $outerColumns] = $this->paginated_columns($query->get_columns());

        // DISTINCT does not work with ROW_NUMBER(): each row has a different number, so
        // no row would be equal to another. Grouping by the same columns gives the same
        // result, because the rows are numbered after the GROUP BY.
        $group = $query->get_group();

        if ($query->is_distinct()) {
            $group = $this->distinct_as_group_by($query);
        }

        // Columns of the subquery: the same ones plus the row number
        $innerColumns = $selected
            . ', ROW_NUMBER() OVER (ORDER BY '
            . $this->order_without_aliases($query)
            . ') AS [__row_num__]';

        // The subquery has no ORDER BY (it is already in OVER()) and no limit.
        $inner = "SELECT {$innerColumns}";
        $inner .= " FROM " . $this->wrap($query->get_table());

        if (!empty($query->get_joins())) {
            $inner .= " " . implode(" ", $query->get_joins());
        }

        $inner .= $this->compile_wheres($query);
        $inner .= $group;
        $inner .= $this->compile_having($query);

        // Order by the row number, to keep the order of OVER()
        // (SQL Server does not keep the order of a subquery by itself).
        $sql = "SELECT {$outerColumns}";
        $sql .= " FROM ({$inner}) AS [__paged__]";
        $sql .= " WHERE [__row_num__] {$rows}";
        $sql .= " ORDER BY [__row_num__] ASC";

        return $sql;
    }

    /**
     * Returns [columns inside the subquery, columns outside]. Outside, only the final name of the
     * column exists: [customers].[name] is [name], and "[name] AS [customer]" is [customer].
     */
    private function paginated_columns(array $columns): array
    {
        $byName = [];

        foreach ($columns as $column) {
            if (preg_match('/^(?:\[[^\]]+\]\.)*\[([^\]]+)\](?: AS \[([^\]]+)\])?$/D', $column, $match) !== 1) {
                // With * or an expression, take everything from the subquery (the row number is removed later).
                return [implode(', ', $columns), '*'];
            }

            // If two columns have the same name, the last one stays, as in a PHP array.
            $byName[$match[2] ?? $match[1]] = $column;
        }

        return [
            implode(', ', $byName),
            implode(', ', array_map(static fn ($name): string => "[{$name}]", array_keys($byName))),
        ];
    }

    /**
     * The ORDER BY to use in OVER(), where a name given with AS does not exist: order_by('total')
     * with select_raw('SUM(value) AS total') becomes SUM(value).
     */
    private function order_without_aliases(builder $query): string
    {
        $order = $this->compile_order_raw($query);

        foreach ($query->get_columns() as $column) {
            if (preg_match('/^(.+)\s+AS\s+\[?(\w+)\]?$/isD', trim($column), $match) !== 1) {
                continue;
            }

            [, $source, $alias] = $match;
            $outsideParentheses = preg_replace('/\((?:[^()]++|(?R))*\)/', '', $source);

            // Several columns in the same select_raw(): there is no way to know which one has the name.
            if (str_contains($outsideParentheses, ',')) {
                continue;
            }

            $item = '/(?<=^|, )\[' . preg_quote($alias, '/') . '\](?= (?:ASC|DESC)\b)/i';

            if (str_contains($source, '?') && preg_match($item, $order) === 1) {
                throw new \LogicException("Paginação no SQL Server: não é possível ordenar por [{$alias}], que tem parâmetros no select_raw(). Ordene pela expressão com order_by_raw().");
            }

            $order = preg_replace_callback($item, static fn (): string => $source, $order);
        }

        return $order;
    }

    /**
     * " GROUP BY col1, col2" with the columns of the SELECT, used to paginate a distinct().
     * It needs column names: with * or an expression there is nothing to group by.
     */
    protected function distinct_as_group_by(builder $query): string
    {
        if ($query->get_group() !== '') {
            throw new \LogicException('distinct() com group_by() não pode ser paginado no SQL Server: use só um dos dois.');
        }

        $columns = [];

        foreach ($query->get_columns() as $column) {
            // Remove the new name: "[name] AS [customer]" is grouped by [name].
            $column = trim(preg_replace('/\s+AS\s+\S+$/i', '', $column));

            if ($column === '*' || str_ends_with($column, '.*') || str_contains($column, '(')) {
                throw new \LogicException('distinct() paginado no SQL Server precisa de colunas simples no select() (sem * nem expressão).');
            }

            $columns[] = $column;
        }

        return ' GROUP BY ' . implode(', ', $columns);
    }

    /**
     * On SQL Server the average (AVG) of an integer column is an integer (the average of 1 and 2 is 1).
     * Multiplying by 1.0 makes the result have decimals.
     */
    public function compile_aggregate(string $function, string $column): string
    {
        if ($function === 'AVG') {
            return "AVG({$column} * 1.0)";
        }

        return parent::compile_aggregate($function, $column);
    }

    /**
     * In a VALUES with several rows, SQL Server chooses one type for each column. If one row sends
     * text ('10.50') and another an integer (10), it tries to turn the text into an integer
     * and gives an error. With everything as text, each value is converted
     * to the type of the table's column.
     */
    public function binds_bulk_values_as_text(): bool
    {
        return true;
    }

    /**
     * SQL Server accepts at most 2100 values with ? in one command; 2000 stays below that.
     */
    public function max_insert_parameters(): int
    {
        return 2000;
    }

    /**
     * MERGE ... WITH (HOLDLOCK): updates the rows that have the key and inserts the others.
     * HOLDLOCK stops two requests at the same moment from inserting the same key.
     * SQL Server requires a semicolon at the end of MERGE.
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

    /**
     * The SELECT with its columns. They already come in brackets from sanitize_identifier(), so
     * wrap() must not be called again.
     *
     * TOP N is only written in case 2 (limit without offset). In case 3 this method is not
     * called: compile_row_number_select() writes its own columns.
     */
    protected function compile_columns(builder $query): string
    {
        $select = $query->is_distinct() ? 'SELECT DISTINCT ' : 'SELECT ';

        // TOP N: only with a limit and without an offset (case 2)
        if ($query->get_limit() === 0 || ($query->get_limit() > 0 && !($query->get_offset() > 0))) {
            $select .= "TOP {$query->get_limit()} ";
        }

        return $select . implode(', ', $query->get_columns());
    }

    /**
     * Always returns an empty text, because the limit was already written:
     *
     * - Case 1 (no limit): there is nothing to add.
     * - Case 2 (TOP N, no offset): compile_columns() wrote the TOP.
     * - Case 3 (pagination): compile_row_number_select() does everything,
     *   and this method is not called.
     */
    protected function compile_limit_offset(builder $query): string
    {
        return '';
    }

    /**
     * Next job of the queue: TOP 1 with WITH (ROWLOCK, UPDLOCK, READPAST), which locks the row and
     * skips the ones that another worker is taking.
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
     * Always returns an empty text: on SQL Server the lock goes right after the FROM and is
     * written by compile_base_select(). At the end of the SQL it would be an error.
     * In a query with ROW_NUMBER pagination, compile_select() has already
     * thrown an exception before getting here.
     */
    public function compile_lock(builder $query): string
    {
        return '';
    }

    /**
     * Only the date of a column that also has the time: CAST(column AS DATE).
     */
    protected function compile_date_column(string $column): string
    {
        return "CAST({$column} AS DATE)";
    }

    /**
     * Day, month or year: DATEPART(day|month|year, column).
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return "DATEPART({$part}, {$column})";
    }

    /**
     * The column as text. Without the CAST, SQL Server would turn the text column into a number and give
     * an error on the first row with a UUID ("Conversion failed when converting").
     */
    public function cast_as_text(string $column): string
    {
        return "CAST({$column} AS NVARCHAR(100))";
    }

    /**
     * On SQL Server the column's collation (comparison rules) says if 'a' and 'A' are equal in LIKE;
     * they usually are. With $case_sensitive they are different (a CS collation is used).
     */
    protected function compile_like(string $column, bool $not, bool $case_sensitive): string
    {
        $operator = $not ? 'NOT LIKE' : 'LIKE';

        if ($case_sensitive) {
            return "{$column} COLLATE Latin1_General_CS_AS {$operator} ?";
        }

        return "{$column} {$operator} ?";
    }

    /** The INSERT returns the generated key as a row. */
    public function insert_returns_id(): bool
    {
        return true;
    }

    /** SCOPE_IDENTITY() is the key of this INSERT. PDO's lastInsertId() could return a key generated by a trigger in another table. */
    public function compile_insert_get_id(string $insert): string
    {
        return $insert . '; SELECT CAST(SCOPE_IDENTITY() AS BIGINT) AS [mucrm_id]';
    }

    /** With the T, SQL Server reads year-month-day whatever the language of the login. */
    public function date_format(): string
    {
        return 'Y-m-d\TH:i:s';
    }

    /** SELECT that returns one row when the table (1st ?) has the column (2nd ?). */
    public function compile_column_exists(): string
    {
        return "SELECT 1 AS ok FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = ? AND COLUMN_NAME = ?";
    }

    /** SQL Server accepts at most 2100 values with ? per command, counting the whole query. */
    public function max_in_parameters(): ?int
    {
        return 500;
    }

    /** The value as it is written in the SQL of a long where_in(), or null when it must go with a ?. */
    public function in_literal(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        // Text with quotes or backslashes is not written in the SQL (it goes with a ?); PDO would confuse ? and : with parameters.
        if (is_string($value) && preg_match('/^[^\'"\\\\?:\x00-\x1F]+$/Du', $value) === 1) {
            return "N'{$value}'";
        }

        return null;
    }

    /** Reads a value inside a JSON column, as text. JSON_VALUE exists since SQL Server 2016. */
    public function compile_json_path(string $column, array $path): string
    {
        return "JSON_VALUE({$column}, " . $this->json_path_literal($path) . ')';
    }

    /** Turns the text into a number, or NULL when it is not one. */
    public function compile_json_number(string $expression): string
    {
        return "TRY_CAST({$expression} AS DECIMAL(38, 10))";
    }
}
