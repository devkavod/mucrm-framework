<?php

namespace MUCRM\Tests\queue;

use MUCRM\engine\database\connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * O que a fila usa da conexão: callbacks de depois do commit que não se atrapalham,
 * transação aberta desfeita e o reconhecimento de conexão que caiu.
 */
class connection_recovery_test extends TestCase
{
    protected function setUp(): void
    {
        connection::flush();
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE invoices (number TEXT)');
        connection::swap_for_test($pdo);
    }

    protected function tearDown(): void
    {
        connection::flush();
    }

    public function test_after_commit_callback_that_fails_does_not_stop_the_others(): void
    {
        $ran = [];
        $db  = connection::get_instance();

        $db->beginTransaction();
        connection::after_commit(static function () use (&$ran): void {
            $ran[] = 'primeiro';

            throw new RuntimeException('Redis fora');
        });
        connection::after_commit(static function () use (&$ran): void {
            $ran[] = 'segundo';

            throw new RuntimeException('outro erro');
        });
        connection::after_commit(static function () use (&$ran): void {
            $ran[] = 'terceiro';
        });

        try {
            $db->commit();
            $this->fail('o erro se perdeu');
        } catch (RuntimeException $e) {
            $this->assertSame('Redis fora', $e->getMessage());
        }

        $this->assertSame(['primeiro', 'segundo', 'terceiro'], $ran);
    }

    public function test_rollback_to_levels_undoes_only_what_was_opened_after(): void
    {
        $db = connection::get_instance();
        $db->beginTransaction();
        $db->exec("INSERT INTO invoices VALUES ('NF-1')");

        $levels = connection::transaction_levels();
        $this->assertFalse(connection::rollback_to_levels($levels), 'nada ficou aberto');

        $db->beginTransaction();
        $db->beginTransaction();
        $db->exec("INSERT INTO invoices VALUES ('NF-2')");
        $this->assertTrue(connection::rollback_to_levels($levels));

        $db->commit();
        $this->assertSame(['NF-1'], $db->query('SELECT number FROM invoices')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return array<string, array{\Throwable, bool}> */
    public static function errors(): array
    {
        return [
            'mysql'         => [new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'), true],
            'pgsql linux'   => [new \PDOException('SQLSTATE[57P01]: Admin shutdown: 7 FATAL:  terminating connection due to administrator command'), true],
            'pgsql windows' => [new \PDOException('SQLSTATE[HY000]: General error: 7 could not receive data from server: Software caused connection abort'), true],
            'sqlsrv'        => [new \PDOException('SQLSTATE[08S01]: [Microsoft][ODBC Driver 17 for SQL Server]Communication link failure'), true],
            'embrulhado'    => [new RuntimeException('consulta falhou', 0, new \PDOException('server has gone away')), true],
            'chave'         => [new \PDOException('SQLSTATE[23000]: Integrity constraint violation'), false],
            'deadlock'      => [new \PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock'), false],
            'da aplicação'  => [new RuntimeException('o servidor do cliente: server has gone away'), false],
        ];
    }

    #[DataProvider('errors')]
    public function test_recognizes_a_lost_connection(\Throwable $error, bool $lost): void
    {
        $this->assertSame($lost, connection::lost_connection($error));
    }
}
