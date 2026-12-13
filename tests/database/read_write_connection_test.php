<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\database\connection;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Leitura na réplica, escrita no primário; dentro de transação, tudo no primário.
 */
class read_write_connection_test extends TestCase
{
    private PDO $write;

    private PDO $read;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('PDO sqlite indisponível.');
        }

        $this->write = new PDO('sqlite::memory:');
        $this->read  = new PDO('sqlite::memory:');
        $this->write->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->read->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->write->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
        $this->read->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
        $this->write->exec("INSERT INTO items (id, name) VALUES (1, 'write-only')");
        $this->read->exec("INSERT INTO items (id, name) VALUES (1, 'read-only')");

        connection::swap_for_test($this->write, [$this->read]);
    }

    protected function tearDown(): void
    {
        connection::flush();
    }

    public function test_is_read_sql(): void
    {
        $this->assertTrue(connection::is_read_sql('SELECT * FROM users'));
        $this->assertTrue(connection::is_read_sql("  \nSHOW TABLES"));
        $this->assertTrue(connection::is_read_sql('WITH cte AS (SELECT 1) SELECT * FROM cte'));
        $this->assertFalse(connection::is_read_sql('INSERT INTO users VALUES (1)'));
        $this->assertFalse(connection::is_read_sql('UPDATE users SET a=1'));
        $this->assertFalse(connection::is_read_sql('DELETE FROM users'));
        $this->assertFalse(connection::is_read_sql('WITH cte AS (SELECT 1) INSERT INTO t SELECT * FROM cte'));
    }

    public function test_select_fora_de_transacao_usa_replica(): void
    {
        $db   = connection::get_instance();
        $rows = $db->select('SELECT name FROM items WHERE id = ?', [1]);

        $this->assertSame('read-only', $rows[0]->name);
        $this->assertSame($this->write, $db->getPdo());
        $this->assertSame($this->read, $db->getReadPdo());
    }

    public function test_insert_usa_primario(): void
    {
        $db = connection::get_instance();
        $db->prepare('INSERT INTO items (id, name) VALUES (?, ?)')->execute([2, 'novo']);

        $onWrite = $this->write->query('SELECT name FROM items WHERE id = 2')->fetchColumn();
        $onRead  = $this->read->query('SELECT name FROM items WHERE id = 2')->fetchColumn();

        $this->assertSame('novo', $onWrite);
        $this->assertFalse($onRead);
    }

    public function test_select_dentro_de_transacao_usa_primario(): void
    {
        $db = connection::get_instance();
        $db->beginTransaction();

        try {
            $stmt = $db->prepare('SELECT name FROM items WHERE id = ?');
            $stmt->execute([1]);
            $name = $stmt->fetchColumn();
            $this->assertSame('write-only', $name);
        } finally {
            $db->rollBack();
        }
    }

    public function test_sem_replica_leitura_e_escrita_sao_o_mesmo_pdo(): void
    {
        connection::flush();
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db = connection::swap_for_test($pdo);

        $this->assertSame($pdo, $db->getPdo());
        $this->assertSame($pdo, $db->getReadPdo());
    }

    public function test_read_configs_aceita_lista_e_host_array(): void
    {
        $method = new \ReflectionMethod(connection::class, 'read_configs');
        $method->setAccessible(true);

        $write = [
            'host'     => 'primary',
            'port'     => '3306',
            'database' => 'app',
            'username' => 'u',
            'password' => 'p',
        ];

        \MUCRM\engine\core\config::set('system.database.mysql.read', [
            ['host' => 'r1'],
            ['host' => 'r2', 'port' => '3307'],
        ]);
        $list = $method->invoke(null, \MUCRM\engine\core\config::get('system.database.mysql.read'), $write);
        $this->assertCount(2, $list);
        $this->assertSame('r1', $list[0]['host']);
        $this->assertSame('3306', $list[0]['port']);
        $this->assertSame('r2', $list[1]['host']);
        $this->assertSame('3307', $list[1]['port']);

        \MUCRM\engine\core\config::set('system.database.mysql.read', [
            'host' => ['a', 'b'],
            'port' => '3308',
        ]);
        $hosts = $method->invoke(null, \MUCRM\engine\core\config::get('system.database.mysql.read'), $write);
        $this->assertSame(['a', 'b'], array_column($hosts, 'host'));
        $this->assertSame('3308', $hosts[0]['port']);

        \MUCRM\engine\core\config::set('system.database.mysql.read', []);
        $this->assertSame([], $method->invoke(null, \MUCRM\engine\core\config::get('system.database.mysql.read'), $write));
    }
}
