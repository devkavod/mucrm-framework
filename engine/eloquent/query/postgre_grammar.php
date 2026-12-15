<?php

namespace MUCRM\engine\eloquent\query;

/**
 * PostgreSQL grammar.
 *
 * Compiles SQL queries for PostgreSQL.
 */
class postgre_grammar extends grammar
{
    /**
     * Wraps the identifier in double quotes: "column".
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    /**
     * Builds the SELECT from columns already sanitized by sanitize_identifier().
     * Do not call wrap() again — the columns already carry quotes by the time they get here.
     * PostgreSQL has no TOP N — pagination uses LIMIT/OFFSET.
     */
    protected function compile_columns(\MUCRM\engine\eloquent\builder $query): string
    {
        return $this->select_keyword($query) . implode(', ', $query->get_columns());
    }

    /**
     * INSERT ... ON CONFLICT (key) DO UPDATE SET col = EXCLUDED.col.
     * With no column to update: ON CONFLICT (key) DO NOTHING.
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

    protected function compile_limit_offset(\MUCRM\engine\eloquent\builder $query): string
    {
        if ($query->get_limit() > 0) {
            $sql = " LIMIT {$query->get_limit()}";

            if ($query->get_offset() > 0) {
                $sql .= " OFFSET {$query->get_offset()}";
            }

            return $sql;
        }

        return '';
    }

    /**
     * Uses FOR UPDATE SKIP LOCKED.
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
     * On PostgreSQL, a pessimistic lock is FOR UPDATE at the end of the SELECT.
     * Use it inside a transaction (DB::transaction).
     */
    public function compile_lock(\MUCRM\engine\eloquent\builder $query): string
    {
        return $query->useLock ? ' FOR UPDATE' : '';
    }

    /**
     * PostgreSQL: EXTRACT(DAY|MONTH|YEAR FROM column).
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return 'EXTRACT(' . strtoupper($part) . " FROM {$column})";
    }

    /**
     * PostgreSQL will not compare text with an integer ("operator does not exist").
     */
    public function cast_as_text(string $column): string
    {
        return "CAST({$column} AS TEXT)";
    }

    /**
     * PostgreSQL: LIKE is already case-sensitive; case-insensitive matching uses ILIKE.
     */
    protected function compile_like(string $column, bool $not, bool $case_sensitive): string
    {
        $operator = $case_sensitive ? 'LIKE' : 'ILIKE';

        return "{$column} " . ($not ? 'NOT ' : '') . "{$operator} ?";
    }
}
