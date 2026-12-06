<?php

namespace MUCRM\Tests\query_builder;

use MUCRM\engine\eloquent\builder;
use MUCRM\Tests\support\fake_pdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Base dos testes do Query builder.
 *
 * - query($driver, $table): builder ligado a uma conexão fake_pdo do driver informado.
 * - q($driver, 'Tabela.Coluna'): o identificador com o delimitador do driver.
 */
abstract class query_builder_case extends TestCase
{
    /** @var array<string, PDO> */
    private array $connections = [];

    public static function drivers(): array
    {
        return [
            'mysql'  => ['mysql'],
            'sqlsrv' => ['sqlsrv'],
        ];
    }

    protected function connection(string $driver): PDO
    {
        return $this->connections[$driver] ??= new fake_pdo($driver);
    }

    protected function query(string $driver, string $table = 'Character'): builder
    {
        return new builder($this->connection($driver), $table);
    }

    /**
     * Envelopa um identificador (com ou sem tabela) no padrão do driver.
     */
    protected function q(string $driver, string $identifier): string
    {
        [$open, $close] = match ($driver) {
            'sqlsrv', 'dblib' => ['[', ']'],
            'pgsql'           => ['"', '"'],
            default           => ['`', '`'],
        };

        return implode('.', array_map(static fn ($part) => $open . $part . $close, explode('.', $identifier)));
    }

    /**
     * SQL esperado: "SELECT * FROM <tabela> WHERE <condições>".
     */
    protected function select_where(string $driver, string $conditions, string $table = 'Character'): string
    {
        return 'SELECT * FROM ' . $this->q($driver, $table) . ' WHERE ' . $conditions;
    }
}
