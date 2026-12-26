<?php

namespace MUCRM\engine\eloquent\query;

/**
 * Writes the SQL of the queries for MySQL 5.7+ and MariaDB.
 *
 * What is different here:
 *
 * 1) Names in backticks: `column`, `table`
 *
 * 2) Pagination with LIMIT and OFFSET:
 *    SELECT `col` FROM `tabela` LIMIT 10 OFFSET 20
 *
 * 3) Lock of the rows that are read, with FOR UPDATE at the end of the SELECT:
 *    SELECT `col` FROM `tabela` WHERE ... LIMIT 1 FOR UPDATE
 *    Use it inside a transaction (DB::transaction).
 *
 * 4) The queue takes the next job with FOR UPDATE SKIP LOCKED (MySQL 8.0.1+ and MariaDB 10.6+),
 *    which skips the jobs that another worker is taking. On older servers it is only FOR UPDATE:
 *    the workers wait for each other.
 */
class mysql_grammar extends grammar
{
    /** true to use SKIP LOCKED when taking a job. */
    private bool $skipLocked = true;

    /**
     * @param bool $skipLocked false on servers that do not have SKIP LOCKED
     *                         (see supports_skip_locked()).
     */
    public function __construct(bool $skipLocked = true)
    {
        $this->skipLocked = $skipLocked;
    }

    /**
     * Does the server have SKIP LOCKED? MySQL 8.0.1+ and MariaDB 10.6+ do.
     *
     * @param string $serverVersion Version reported by the server
     *                              (PDO::ATTR_SERVER_VERSION), e.g. "8.0.36" or
     *                              "10.4.32-MariaDB". When it cannot be understood, the answer is true.
     */
    public static function supports_skip_locked(string $serverVersion): bool
    {
        if (preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $serverVersion, $m)) {
            return version_compare($m[1], '10.6.0', '>=');
        }

        if (preg_match('/^(\d+\.\d+\.\d+)/', $serverVersion, $m)) {
            return version_compare($m[1], '8.0.1', '>=');
        }

        return true;
    }
    /**
     * Puts the name in backticks: `column`.
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '`' . str_replace('`', '``', $value) . '`';
    }

    /**
     * The SELECT with its columns. They already come in backticks from sanitize_identifier(),
     * so wrap() must not be called again. MySQL does not
     * have TOP N: the limit is written with LIMIT/OFFSET.
     */
    protected function compile_columns(\MUCRM\engine\eloquent\builder $query): string
    {
        return $this->select_keyword($query) . implode(', ', $query->get_columns());
    }

    /**
     * INSERT ... ON DUPLICATE KEY UPDATE col = VALUES(col).
     *
     * MySQL itself chooses the table's unique index or primary key. $uniqueBy is only used
     * when there is no column to update (the UPDATE then changes nothing).
     * VALUES(col) works on MySQL 5.7/8 and on MariaDB.
     */
    public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string
    {
        $sets = [];

        foreach ($update as $column) {
            $sets[] = "{$column} = VALUES({$column})";
        }

        if ($sets === []) {
            $sets[] = "{$uniqueBy[0]} = {$uniqueBy[0]}";
        }

        return $this->compile_insert_many($table, $columns, $rows) . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
    }

    /** The LIMIT and OFFSET of the query. */
    protected function compile_limit_offset(\MUCRM\engine\eloquent\builder $query): string
    {
        $limit  = $query->get_limit();
        $offset = $query->get_offset() > 0 ? " OFFSET {$query->get_offset()}" : '';

        if ($limit !== null && $limit >= 0) {
            return " LIMIT {$limit}{$offset}";
        }

        // MySQL does not accept OFFSET without LIMIT, so use the largest number as the limit.
        return $offset === '' ? '' : ' LIMIT ' . PHP_INT_MAX . $offset;
    }

    /**
     * Next job of the queue, with FOR UPDATE SKIP LOCKED (MySQL 8.0.1+ and MariaDB 10.6+) or, when the
     * server does not have it, only FOR UPDATE.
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

        FOR UPDATE" . ($this->skipLocked ? ' SKIP LOCKED' : '') . "
    ";
    }

    /**
     * On MySQL the lock is FOR UPDATE at the end of the SELECT.
     * Use it inside a transaction (DB::transaction).
     */
    public function compile_lock(\MUCRM\engine\eloquent\builder $query): string
    {
        return $query->useLock ? ' FOR UPDATE' : '';
    }

    /** Reads a value inside a JSON column, as text. */
    public function compile_json_path(string $column, array $path): string
    {
        $value = "JSON_EXTRACT({$column}, " . $this->json_path_literal($path) . ')';

        // Without this, a null inside the JSON would become the text 'null'; in the other databases it is NULL.
        return "(CASE WHEN JSON_TYPE({$value}) = 'NULL' THEN NULL ELSE JSON_UNQUOTE({$value}) END)";
    }

    /** Turns the text into a number, or NULL when it is not one. */
    public function compile_json_number(string $expression): string
    {
        return "(CASE WHEN {$expression} REGEXP '^-?[0-9]+([.][0-9]+)?([eE][-+]?[0-9]+)?$' THEN CAST({$expression} AS DECIMAL(38, 10)) END)";
    }
}
