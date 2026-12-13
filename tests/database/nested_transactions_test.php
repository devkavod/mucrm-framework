<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\database\connection;
use MUCRM\engine\database\manages_transactions;
use MUCRM\Tests\support\fake_pdo;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Transação aninhada com savepoint, after_commit por nível e repetição em deadlock.
 */
class nested_transactions_test extends TestCase
{
    private fake_pdo $pdo;
    private object $db;

    protected function setUp(): void
    {
        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT)');
        $this->db = connection::swap_for_test($this->pdo);
    }

    protected function tearDown(): void
    {
        connection::flush();
    }

    public function test_transaction_commits_and_returns_the_result(): void
    {
        $result = $this->db->transaction(function () {
            $this->insert('P-1');

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(['P-1'], $this->codes());
        $this->assertSame(0, $this->db->transaction_level());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function test_error_rolls_back_and_rethrows(): void
    {
        try {
            $this->db->transaction(function () {
                $this->insert('P-1');
                throw new RuntimeException('falhou');
            });
            $this->fail('A exceção não subiu.');
        } catch (RuntimeException $e) {
            $this->assertSame('falhou', $e->getMessage());
        }

        $this->assertSame([], $this->codes());
        $this->assertSame(0, $this->db->transaction_level());
    }

    public function test_nested_transactions_commit_together(): void
    {
        $levels = [];

        $this->db->transaction(function () use (&$levels) {
            $levels[] = $this->db->transaction_level();
            $this->insert('pedido');

            $this->db->transaction(function () use (&$levels) {
                $levels[] = $this->db->transaction_level();
                $this->insert('estoque');

                $this->db->transaction(function () use (&$levels) {
                    $levels[] = $this->db->transaction_level();
                    $this->insert('financeiro');
                });
            });

            $levels[] = $this->db->transaction_level();
        });

        $this->assertSame([1, 2, 3, 1], $levels);
        $this->assertSame(['pedido', 'estoque', 'financeiro'], $this->codes());
        $this->assertSame(0, $this->db->transaction_level());
    }

    public function test_caught_inner_error_undoes_only_the_savepoint(): void
    {
        $this->db->transaction(function () {
            $this->insert('pedido');

            try {
                $this->db->transaction(function () {
                    $this->insert('estoque');
                    throw new RuntimeException('sem estoque');
                });
            } catch (RuntimeException) {
                // O pedido segue, sem a baixa de estoque.
            }

            $this->assertSame(1, $this->db->transaction_level());
            $this->insert('aviso');
        });

        $this->assertSame(['pedido', 'aviso'], $this->codes());
    }

    public function test_uncaught_inner_error_undoes_everything(): void
    {
        try {
            $this->db->transaction(function () {
                $this->insert('pedido');

                $this->db->transaction(function () {
                    $this->insert('estoque');
                    throw new RuntimeException('sem estoque');
                });
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->codes());
        $this->assertSame(0, $this->db->transaction_level());
    }

    public function test_manual_begin_commit_rollback_nest(): void
    {
        $this->db->beginTransaction();
        $this->insert('pedido');

        $this->db->beginTransaction();
        $this->insert('estoque');
        $this->assertSame(2, $this->db->transaction_level());
        $this->db->rollBack();

        $this->db->beginTransaction();
        $this->insert('financeiro');
        $this->db->commit();

        $this->assertSame(1, $this->db->transaction_level());
        $this->db->commit();

        $this->assertSame(['pedido', 'financeiro'], $this->codes());
        $this->assertSame(0, $this->db->transaction_level());
    }

    // ─── after_commit por nível ─────────────────────────────────────────────

    public function test_after_commit_runs_once_after_the_outer_commit(): void
    {
        $ran = [];

        $this->db->transaction(function () use (&$ran) {
            connection::after_commit(function () use (&$ran) { $ran[] = 'fora'; });

            $this->db->transaction(function () use (&$ran) {
                connection::after_commit(function () use (&$ran) { $ran[] = 'dentro'; });
            });

            $this->assertSame([], $ran, 'O commit do savepoint não dispara nada.');
        });

        $this->assertSame(['fora', 'dentro'], $ran);
    }

    public function test_inner_rollback_discards_only_its_callbacks(): void
    {
        $ran = [];

        $this->db->transaction(function () use (&$ran) {
            connection::after_commit(function () use (&$ran) { $ran[] = 'pedido'; });

            try {
                $this->db->transaction(function () use (&$ran) {
                    connection::after_commit(function () use (&$ran) { $ran[] = 'estoque'; });

                    $this->db->transaction(function () use (&$ran) {
                        connection::after_commit(function () use (&$ran) { $ran[] = 'mais fundo'; });
                    });

                    throw new RuntimeException('sem estoque');
                });
            } catch (RuntimeException) {
            }

            connection::after_commit(function () use (&$ran) { $ran[] = 'aviso'; });
        });

        $this->assertSame(['pedido', 'aviso'], $ran);
    }

    public function test_outer_rollback_discards_all_callbacks(): void
    {
        $ran = [];

        try {
            $this->db->transaction(function () use (&$ran) {
                connection::after_commit(function () use (&$ran) { $ran[] = 'x'; });
                $this->db->transaction(fn () => connection::after_commit(function () use (&$ran) { $ran[] = 'y'; }));
                throw new RuntimeException('falhou');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $ran);

        // Sem transação, roda na hora.
        connection::after_commit(function () use (&$ran) { $ran[] = 'agora'; });
        $this->assertSame(['agora'], $ran);
    }

    // ─── Deadlock ───────────────────────────────────────────────────────────

    public function test_deadlock_is_retried_up_to_attempts(): void
    {
        $calls = 0;

        $result = $this->db->transaction(function () use (&$calls) {
            $calls++;
            $this->insert("tentativa {$calls}");

            if ($calls < 3) {
                throw $this->deadlock();
            }

            return 'fechou';
        }, attempts: 3);

        $this->assertSame('fechou', $result);
        $this->assertSame(3, $calls);
        $this->assertSame(['tentativa 3'], $this->codes(), 'As tentativas que falharam foram desfeitas.');
    }

    public function test_deadlock_gives_up_after_attempts(): void
    {
        $calls = 0;

        try {
            $this->db->transaction(function () use (&$calls) {
                $calls++;
                throw $this->deadlock();
            }, attempts: 2);
            $this->fail('A exceção não subiu.');
        } catch (PDOException $e) {
            $this->assertSame('40001', $e->errorInfo[0]);
        }

        $this->assertSame(2, $calls);
    }

    public function test_other_errors_are_not_retried(): void
    {
        $calls = 0;

        try {
            $this->db->transaction(function () use (&$calls) {
                $calls++;
                throw new RuntimeException('regra de negócio');
            }, attempts: 5);
        } catch (RuntimeException) {
        }

        $this->assertSame(1, $calls);
    }

    public function test_only_the_outer_transaction_retries(): void
    {
        $outer = 0;
        $inner = 0;

        $this->db->transaction(function () use (&$outer, &$inner) {
            $outer++;

            $this->db->transaction(function () use (&$inner, $outer) {
                $inner++;

                if ($outer === 1) {
                    throw $this->deadlock();
                }
            }, attempts: 5);
        }, attempts: 2);

        $this->assertSame(2, $outer, 'A de fora repetiu inteira.');
        $this->assertSame(2, $inner, 'A de dentro não repetiu sozinha.');
    }

    public function test_caused_by_deadlock(): void
    {
        $mysqlDeadlock = $this->pdo_error('HY000', 1213);
        $mysqlLockWait = $this->pdo_error('HY000', 1205);
        $sqlsrvVictim  = $this->pdo_error('40001', 1205);
        $pgDeadlock    = $this->pdo_error('40P01', 7);

        $this->assertTrue(self::check($mysqlDeadlock, 'mysql'));
        $this->assertFalse(self::check($mysqlLockWait, 'mysql'), 'Espera de lock no MySQL não é deadlock.');
        $this->assertTrue(self::check($this->pdo_error('HY000', 1205), 'sqlsrv'), 'No SQL Server, 1205 é deadlock.');
        $this->assertTrue(self::check($sqlsrvVictim, 'sqlsrv'));
        $this->assertTrue(self::check($pgDeadlock, 'pgsql'));
        $this->assertTrue(self::check(new RuntimeException('embrulhada', 0, $mysqlDeadlock), 'mysql'));
        $this->assertFalse(self::check(new RuntimeException('outra'), 'mysql'));
    }

    // ─── Ajudantes ──────────────────────────────────────────────────────────

    private static function check(\Throwable $e, string $driver): bool
    {
        return deadlock_probe::caused_by_deadlock($e, $driver);
    }

    private function deadlock(): PDOException
    {
        return $this->pdo_error('40001', 1213, 'Deadlock found when trying to get lock');
    }

    private function pdo_error(string $state, int $code, string $message = 'erro'): PDOException
    {
        $e            = new PDOException($message);
        $e->errorInfo = [$state, $code, $message];

        return $e;
    }

    private function insert(string $code): void
    {
        $this->db->prepare('INSERT INTO orders (code) VALUES (?)')->execute([$code]);
    }

    /** @return list<string> */
    private function codes(): array
    {
        return $this->pdo->query('SELECT code FROM orders ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }
}

/** Acesso ao método estático do trait nos testes. */
final class deadlock_probe
{
    use manages_transactions;

    private \PDO $pdo;
}
