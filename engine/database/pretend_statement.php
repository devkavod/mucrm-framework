<?php

namespace MUCRM\engine\database;

/**
 * Used while migrations run with --pretend: has the methods of a PDOStatement
 * that a write uses, but executes nothing.
 */
final class pretend_statement
{
    public function execute(?array $params = null): bool
    {
        return true;
    }

    /** Accepts the value and does nothing. */
    public function bindValue(int|string $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        return true;
    }

    /** Accepts the variable and does nothing. */
    public function bindParam(int|string $param, mixed &$var, int $type = \PDO::PARAM_STR): bool
    {
        return true;
    }

    /** Always 0: no row was changed. */
    public function rowCount(): int
    {
        return 0;
    }

    /** Always 0: there is no result. */
    public function columnCount(): int
    {
        return 0;
    }

    /** Always false: there is no other result. */
    public function nextRowset(): bool
    {
        return false;
    }

    /** Always false: there are no rows. */
    public function fetch(int $mode = \PDO::FETCH_DEFAULT): mixed
    {
        return false;
    }

    /** Always false: there are no rows. */
    public function fetchColumn(int $column = 0): mixed
    {
        return false;
    }

    /** Always an empty list: there are no rows. */
    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT): array
    {
        return [];
    }

    /** Does nothing; returns true like the real one. */
    public function closeCursor(): bool
    {
        return true;
    }
}
