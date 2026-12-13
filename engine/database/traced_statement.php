<?php

namespace MUCRM\engine\database;

use PDOStatement;

/**
 * Decorador de PDOStatement: o span db.query e as métricas cobrem o execute().
 * Só é usado quando o tracer tem exportador ou as métricas estão ligadas.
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
