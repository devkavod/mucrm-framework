<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\database\connection_proxy;
use MUCRM\engine\eloquent\container;

/**
 * O mesmo teste em todos os bancos: 'fake' é o SQLite em memória com a gramática do MySQL
 * (roda sempre) e os outros são bancos reais, pulados sem MUCRM_TEST_{DRIVER}_DSN.
 *
 *   #[DataProvider('databases')]
 *   public function test_x(string $driver): void
 *   {
 *       $db = $this->open($driver, 'orm');
 *       $this->make_table('customers', ['name VARCHAR(50)']);   // id automático na frente
 *   }
 */
trait any_database
{
    use live_database;

    /** @return array<string, array{0: string}> */
    public static function databases(): array
    {
        return ['fake' => ['fake']] + self::real_databases();
    }

    /** @return array<string, array{0: string}> */
    public static function real_databases(): array
    {
        return self::live_drivers() + ['dblib' => ['dblib']];
    }

    protected function tearDown(): void
    {
        $this->live_drop();
    }

    private function open(string $driver, string $prefix): connection_proxy
    {
        config::set('system.debug', false);

        if ($driver === 'fake') {
            $this->driver = 'fake';
            $this->pdo    = new fake_pdo('mysql');
            container::set('db', connection::swap_for_test($this->pdo));
        } else {
            $this->live_connect($driver, $prefix);
        }

        return connection::get_instance();
    }

    private function is_sql_server(): bool
    {
        return in_array($this->driver, ['sqlsrv', 'dblib'], true);
    }

    /** @param list<string> $columns DDL que todos os bancos aceitam. */
    private function make_table(string $table, array $columns, bool $id = true): void
    {
        if ($id) {
            array_unshift($columns, match ($this->driver) {
                'fake'            => 'id INTEGER PRIMARY KEY AUTOINCREMENT',
                'mysql'           => 'id BIGINT AUTO_INCREMENT PRIMARY KEY',
                'pgsql'           => 'id BIGSERIAL PRIMARY KEY',
                'sqlsrv', 'dblib' => 'id BIGINT IDENTITY(1,1) PRIMARY KEY',
            });
        }

        $this->pdo->exec("CREATE TABLE {$table} (" . implode(', ', $columns) . ')');
    }

    private function value(string $sql): string
    {
        return (string) $this->pdo->query($sql)->fetchColumn();
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map('strval', $this->pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
    }
}
