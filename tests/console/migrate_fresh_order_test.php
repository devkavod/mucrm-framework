<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\database\migrations\migrator;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

/**
 * migrate:fresh quando uma tabela antiga aponta para uma mais nova: o banco recusa apagar a
 * nova primeiro, então ela é tentada de novo depois das outras.
 */
class migrate_fresh_order_test extends TestCase
{
    private fake_pdo $pdo;
    private mixed $database = null;

    protected function setUp(): void
    {
        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        connection::swap_for_test($this->pdo);
        $this->database = config::get('system.database');
        config::set('system.database.default', 'mysql');
    }

    protected function tearDown(): void
    {
        config::set('system.database', $this->database);
    }

    private function drop(string ...$tables): void
    {
        (new \ReflectionMethod(migrator::class, 'drop_blocked'))->invoke(new migrator(sys_get_temp_dir()), $tables);
    }

    /** @return list<string> */
    private function tables(): array
    {
        return $this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function test_drops_in_the_order_the_database_accepts(): void
    {
        $this->pdo->exec('CREATE TABLE cities (id INTEGER PRIMARY KEY)');
        $this->pdo->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, city_id INTEGER REFERENCES cities (id))');
        $this->pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER REFERENCES customers (id))');
        $this->pdo->exec('INSERT INTO cities VALUES (1)');
        $this->pdo->exec('INSERT INTO customers VALUES (1, 1)');
        $this->pdo->exec('INSERT INTO orders VALUES (1, 1)');

        $this->drop('cities', 'customers', 'orders');

        $this->assertSame([], $this->tables());
    }

    public function test_shows_the_database_error_when_nothing_can_be_dropped(): void
    {
        $this->pdo->exec('CREATE TABLE cities (id INTEGER PRIMARY KEY)');
        $this->pdo->exec('CREATE TABLE other_system (id INTEGER PRIMARY KEY, city_id INTEGER REFERENCES cities (id))');
        $this->pdo->exec('INSERT INTO cities VALUES (1)');
        $this->pdo->exec('INSERT INTO other_system VALUES (1, 1)');

        try {
            $this->drop('cities');
            $this->fail('devia falhar');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->assertStringContainsStringIgnoringCase('foreign key', $e->getMessage() . ($e->getPrevious()?->getMessage() ?? ''));
        }

        $this->assertSame(['cities', 'other_system'], $this->tables());
    }
}
