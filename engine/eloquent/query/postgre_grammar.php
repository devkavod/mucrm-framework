<?php

namespace MUCRM\engine\eloquent\query;

/**
 * Writes the SQL of the queries for PostgreSQL.
 */
class postgre_grammar extends grammar
{
    /**
     * Puts the name in double quotes: "column".
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    /**
     * The SELECT with its columns. They already come in quotes from sanitize_identifier(),
     * so wrap() must not be called again. PostgreSQL does not
     * have TOP N: the limit is written with LIMIT/OFFSET.
     */
    protected function compile_columns(\MUCRM\engine\eloquent\builder $query): string
    {
        return $this->select_keyword($query) . implode(', ', $query->get_columns());
    }

    /**
     * INSERT ... ON CONFLICT (key) DO UPDATE SET col = EXCLUDED.col.
     * Without a column to update: ON CONFLICT (key) DO NOTHING.
     * The key needs a unique index (or it must be the primary key).
     */
    public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string
    {
        $sql = $this->compile_insert_many($table, $columns, $rows) . ' ON CONFLICT (' . implode(', ', $uniqueBy) . ')';

        if ($update === []) {
            return $sql . ' DO NOTHING';
        }

        $sets = [];

        foreach ($update as $column) {
            $sets[] = "{$column} = EXCLUDED.{$column}";
        }

        return $sql . ' DO UPDATE SET ' . implode(', ', $sets);
    }

    /** The LIMIT and OFFSET of the query. */
    protected function compile_limit_offset(\MUCRM\engine\eloquent\builder $query): string
    {
        $limit  = $query->get_limit();
        $offset = $query->get_offset() > 0 ? " OFFSET {$query->get_offset()}" : '';

        if ($limit !== null && $limit >= 0) {
            return " LIMIT {$limit}{$offset}";
        }

        return $offset;
    }

    /**
     * Next job of the queue, with FOR UPDATE SKIP LOCKED (skips the jobs that another worker is taking).
     */
    public function compile_queue_next_job(bool $filterByQueue = false): string
    {
        return "
        SELECT *
        FROM queue_jobs

        WHERE
        (
            reserved_at IS NULL
            OR reserved_at <= :expired
        )

        AND available_at <= :now
        " . ($filterByQueue ? 'AND queue = :queue' : '') . "

        ORDER BY id ASC

        LIMIT 1

        FOR UPDATE SKIP LOCKED
    ";
    }

    /**
     * On PostgreSQL the lock is FOR UPDATE at the end of the SELECT.
     * Use it inside a transaction (DB::transaction).
     */
    public function compile_lock(\MUCRM\engine\eloquent\builder $query): string
    {
        return $query->useLock ? ' FOR UPDATE' : '';
    }

    /**
     * Day, month or year: EXTRACT(DAY|MONTH|YEAR FROM column).
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return 'EXTRACT(' . strtoupper($part) . " FROM {$column})";
    }

    /**
     * The column as text. PostgreSQL gives an error when comparing text with a number ("operator does not exist").
     */
    public function cast_as_text(string $column): string
    {
        return "CAST({$column} AS TEXT)";
    }

    /**
     * On PostgreSQL, 'a' and 'A' are different in LIKE and equal in ILIKE.
     */
    protected function compile_like(string $column, bool $not, bool $case_sensitive): string
    {
        $operator = $case_sensitive ? 'LIKE' : 'ILIKE';

        return "{$column} " . ($not ? 'NOT ' : '') . "{$operator} ?";
    }

    /** The INSERT returns the generated key as a row. */
    public function insert_returns_id(): bool
    {
        return true;
    }

    /** Returns all the columns (RETURNING *) and not "id", because a log table may not have it. */
    public function compile_insert_get_id(string $insert): string
    {
        return $insert . ' RETURNING *';
    }

    /** As text: comparing a boolean column with the number 1 is an error here, and '1' works for boolean and integer columns. */
    public function boolean_value(bool $value): int|string
    {
        return $value ? '1' : '0';
    }

    /** SELECT that returns one row when the table (1st ?) has the column (2nd ?). */
    public function compile_column_exists(): string
    {
        return 'SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?';
    }

    /** Reads a value inside a JSON column, as text. */
    public function compile_json_path(string $column, array $path): string
    {
        $last = array_pop($path);
        $step = static fn (string $key): string => ctype_digit($key) ? $key : "'{$key}'";

        foreach ($path as $key) {
            $column .= '->' . $step($key);
        }

        return "({$column}->>" . $step($last) . ')';
    }

    /** Turns the text into a number, or NULL when it is not one. */
    public function compile_json_number(string $expression): string
    {
        return "(CASE WHEN {$expression} ~ '^-?[0-9]+([.][0-9]+)?([eE][-+]?[0-9]+)?$' THEN CAST({$expression} AS NUMERIC) END)";
    }
}
