<?php

namespace MUCRM\engine\database;

use PDOStatement;

/**
 * Wraps a PDOStatement to measure how long each execute() takes.
 * Used only when tracing or metrics are on.
 */
final class traced_statement
{
    public function __construct(
        private PDOStatement $inner,
        private string $sql,
    ) {
    }

    /** Runs the statement and measures it. */
    public function execute(?array $params = null): bool
    {
        return connection::measure_query(
            $this->sql,
            fn (): bool => $this->inner->execute($params)
        );
    }

    /** Calls the method on the real PDOStatement. */
    public function __call(string $method, array $args): mixed
    {
        return $this->inner->{$method}(...$args);
    }

    /** Reads the property from the real PDOStatement. */
    public function __get(string $name): mixed
    {
        return $this->inner->{$name};
    }
}
