<?php

namespace MUCRM\engine\database;

use MUCRM\engine\telemetry\tracer;
use PDOStatement;

/**
 * Decorador de PDOStatement: o span db.query cobre o execute().
 * Só é usado quando o tracer tem exportador.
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
        return tracer::measure(
            'db.query',
            fn (): bool => $this->inner->execute($params ?? []),
            [
                'db.system'    => 'sql',
                'db.statement' => self::summarize($this->sql),
            ]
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

    private static function summarize(string $sql): string
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;

        if (strlen($sql) > 200) {
            return substr($sql, 0, 197) . '...';
        }

        return $sql;
    }
}
