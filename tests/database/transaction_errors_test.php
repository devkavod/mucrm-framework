<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\database\connection;
use MUCRM\engine\database\connection_proxy;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Erros no meio da transação, com o SQLite em memória no lugar do banco: a transação
 * desfeita pelo próprio banco, o erro no after_commit, o --pretend e as réplicas.
 */
class transaction_errors_test extends TestCase
{
    private PDO $write;

    private PDO $read;

    protected function setUp(): void
    {
        foreach (['write', 'read'] as $name) {
            $this->{$name} = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->{$name}->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
            $this->{$name}->exec("INSERT INTO items VALUES (1, '{$name}')");
        }
    }

    protected function tearDown(): void
    {
        connection_proxy::pretend(null);
        connection::flush();
    }

    private function deadlock(): \PDOException
    {
        $error            = new \PDOException('Deadlock found when trying to get lock');
        $error->errorInfo = ['40001', 1213, 'Deadlock'];

        return $error;
    }

    private function first_name(connection_proxy $db): ?string
    {
        return $db->select('SELECT name FROM items WHERE id = 1')[0]->name ?? null;
    }

    private function names(): array
    {
        return $this->write->query('SELECT name FROM items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Como o MySQL num deadlock: a transação inteira some, com os savepoints. */
    public function test_transaction_undone_by_the_database_never_stores_half(): void
    {
        $db    = connection::swap_for_test($this->write);
        $error = null;

        try {
            $db->transaction(function () use ($db): void {
                $db->statement("INSERT INTO items VALUES (2, 'antes')");

                try {
                    $db->transaction(function (): void {
                        $this->write->rollBack();

                        throw $this->deadlock();
                    });
                } catch (\PDOException) {
                    // Quem chamou engoliu o erro.
                }

                $db->statement("INSERT INTO items VALUES (3, 'depois')");
            });
        } catch (\Throwable $e) {
            $error = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $error);
        $this->assertStringContainsString('desfez a transação inteira', $error->getMessage());
        $this->assertSame(['write'], $this->names());

        // A conexão continua boa.
        $db->transaction(fn () => $db->statement("INSERT INTO items VALUES (4, 'nova')"));
        $this->assertSame(['write', 'nova'], $this->names());
    }

    public function test_error_in_after_commit_does_not_repeat_the_transaction(): void
    {
        $db   = connection::swap_for_test($this->write);
        $runs = 0;

        try {
            $db->transaction(function () use ($db, &$runs): void {
                $runs++;
                $db->statement('INSERT INTO items (name) VALUES (?)', ['pedido']);
                connection::after_commit(fn () => throw $this->deadlock());
            }, 3);
            $this->fail('o erro do callback precisa chegar a quem chamou');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }

        $this->assertSame(1, $runs);
        $this->assertSame(['write', 'pedido'], $this->names());
        $this->assertSame(0, $db->transaction_level());
    }

    public function test_pretend_records_the_writes_and_runs_none(): void
    {
        $db  = connection::swap_for_test($this->write);
        $sql = [];
        connection_proxy::pretend(static function (string $statement) use (&$sql): void {
            $sql[] = $statement;
        });

        $db->statement('INSERT INTO items (name) VALUES (?)', ['x']);
        $db->exec('DELETE FROM items');
        $db->query("UPDATE items SET name = 'y'");
        $this->assertSame('write', $this->first_name($db), 'a leitura continua valendo');
        $this->assertSame(['INSERT INTO items (name) VALUES (?)', 'DELETE FROM items', "UPDATE items SET name = 'y'"], $sql);
        $this->assertSame(['write'], $this->names());

        connection_proxy::pretend(null);
        $db->statement('INSERT INTO items (name) VALUES (?)', ['z']);
        $this->assertSame(['write', 'z'], $this->names());
    }

    public function test_reads_after_a_write_stay_on_the_primary(): void
    {
        $db = connection::swap_for_test($this->write, [$this->read]);
        $this->assertSame('read', $this->first_name($db));

        $db->statement("UPDATE items SET name = 'gravado' WHERE id = 1");
        $this->assertSame('gravado', $this->first_name($db));

        // Novo job ou novo pedido no mesmo processo.
        connection::forget_writes();
        $this->assertSame('read', $this->first_name($db));
    }

    public function test_replica_opens_on_the_first_read_and_may_be_down(): void
    {
        $opened = 0;
        $up     = function () use (&$opened): PDO {
            $opened++;

            return $this->read;
        };
        $down = static fn (): PDO => throw new \PDOException('SQLSTATE[HY000] [2002] Connection refused');

        $db = new connection_proxy($this->write, [$up], 'mysql');
        $db->statement("INSERT INTO items VALUES (3, 'x')");
        $this->first_name($db);
        $this->assertSame(0, $opened, 'quem só grava não abre a réplica');

        $db->forget_writes();
        $this->first_name($db);
        $this->first_name($db);
        $this->assertSame(1, $opened);

        $this->assertSame('write', $this->first_name(new connection_proxy($this->write, [$down], 'mysql')));

        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('read', $this->first_name(new connection_proxy($this->write, [$down, $up], 'mysql')));
        }
    }

    public function test_locking_reads_and_the_primary_flag_never_use_the_replica(): void
    {
        foreach (['SELECT * FROM t FOR UPDATE', 'SELECT * FROM t WITH (UPDLOCK, ROWLOCK) WHERE id = 1', 'SELECT * INTO copia FROM t'] as $sql) {
            $this->assertFalse(connection::is_read_sql($sql), $sql);
        }

        $db = connection::swap_for_test($this->write, [$this->read]);
        $this->assertSame('write', $db->select('SELECT name FROM items', [], true)[0]->name);
        $this->assertSame('write', $this->first_name($db->use_write_connection()));
    }
}
