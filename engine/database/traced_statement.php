<?php

namespace MUCRM\engine\database;

use PDOStatement;

/**
 * PDOStatement decorator: the db.query span and metrics cover execute().
 * Used only when the tracer has an exporter or metrics are enabled.
 */
final class traced_statement
{
    public function __construct(
        private PDOStatement $inner,
        private string $sql,
    ) {
    }

    public function execute(?array $params = null): bool
    {
        return connection::measure_query(
            $this->sql,
            fn (): bool => $this->inner->execute($params ?? [])
        );
    }

    public function __call(string $method, array $args): mixed
    {
        return $this->inner->{$method}(...$args);
    }

    public function __get(string $name): mixed
    {
        return $this->inner->{$name};
    }
}
