<?php

namespace MUCRM\engine\eloquent\query;

/**
 * MySQL grammar.
 *
 * Compiles SQL queries for MySQL 5.7+.
 *
 * How it differs from the generic grammar:
 *
 * 1) Identifiers escaped with backticks: `column`, `table`
 *
 * 2) Pagination through native LIMIT/OFFSET:
 *    SELECT `col` FROM `tabela` LIMIT 10 OFFSET 20
 *
 * 3) Pessimistic lock through FOR UPDATE at the end of the SELECT:
 *    SELECT `col` FROM `tabela` WHERE ... LIMIT 1 FOR UPDATE
 *    Use it inside a transaction (DB::transaction).
 *
 * 4) Queue job pickup through FOR UPDATE SKIP LOCKED (MySQL 8.0.1+ and MariaDB 10.6+).
 *    Older servers use plain FOR UPDATE: concurrent workers wait on each other
 *    instead of skipping a reserved job.
 */
class mysql_grammar extends grammar
{
    /** Whether job pickup uses SKIP LOCKED. */
    private bool $skipLocked = true;

    /**
     * @param bool $skipLocked Pass false on servers without SKIP LOCKED
     *                         (see supports_skip_locked()).
     */
    public function __construct(bool $skipLocked = true)
    {
        $this->skipLocked = $skipLocked;
    }

    /**
     * Whether the server accepts SKIP LOCKED: MySQL 8.0.1+ or MariaDB 10.6+.
     *
     * @param string $serverVersion Version reported by the server
     *                              (PDO::ATTR_SERVER_VERSION), e.g. "8.0.36" or
     *                              "10.4.32-MariaDB". An unreadable version counts as supported.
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
     * Wraps the identifier in backticks: `column`.
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '`' . str_replace('`', '``', $value) . '`';
    }

    /**
     * Builds the SELECT from columns already sanitized by sanitize_identifier().
     * Do not call wrap() again — the columns already carry backticks by the time they get here.
     * MySQL has no TOP N — pagination uses LIMIT/OFFSET.
     */
    protected function compile_columns(\MUCRM\engine\eloquent\builder $query): string
    {
        return $this->select_keyword($query) . implode(', ', $query->get_columns());
    }

    /**
     * INSERT ... ON DUPLICATE KEY UPDATE col = VALUES(col).
     *
     * MySQL picks the unique index or the table's primary key; $uniqueBy is used
     * only when there is no column to update (it becomes an UPDATE that changes nothing).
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
     * Uses FOR UPDATE SKIP LOCKED (MySQL 8.0.1+ and MariaDB 10.6+) or, without
     * support, plain FOR UPDATE.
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
     * On MySQL, a pessimistic lock is FOR UPDATE at the end of the SELECT.
     * Use it inside a transaction (DB::transaction).
     */
    public function compile_lock(\MUCRM\engine\eloquent\builder $query): string
    {
        return $query->useLock ? ' FOR UPDATE' : '';
    }
}
