<?php

namespace MUCRM\engine\database;

use MUCRM\engine\support\log;
use PDO;
use PDOException;

/**
 * Transações com nível: a primeira abre a transação de verdade e as de dentro viram
 * SAVEPOINT. Usado pelo proxy de conexão (e pelo proxy dos testes).
 *
 *   DB::transaction(function () {
 *       pedido::create([...]);
 *
 *       DB::transaction(function () {      // savepoint: o service de estoque abre a sua
 *           estoque::baixar(...);
 *       });
 *   });
 *
 *   DB::transaction($callback, attempts: 3); // repete se o banco escolher esta
 *                                            // transação como vítima de deadlock
 *
 * Erro dentro de uma transação aninhada desfaz só até o savepoint dela e relança a
 * exceção. Se ninguém capturar, a de fora desfaz o resto. connection::after_commit()
 * (o outbox da fila) roda só no commit da transação de fora; o rollback de uma
 * aninhada descarta os callbacks que ela agendou.
 *
 * A classe que usa o trait precisa ter a propriedade $pdo (PDO de escrita). Se tiver
 * connection_name(), o after_commit fica separado por conexão.
 */
trait manages_transactions
{
    /** 0 = sem transação; 1 = a de fora; 2+ = savepoints. */
    private int $transactionLevel = 0;

    /**
     * Nível que conta como "sem transação" para o after_commit. É 0, a não ser no teste
     * de feature: lá a transação do teste (desfeita no fim) é o nível 1, e o commit da
     * transação do app, que vira savepoint, ainda roda os after_commit dela.
     */
    private int $transactionBase = 0;

    /** Nível atual (0 sem transação). */
    public function transaction_level(): int
    {
        // Um deadlock no MySQL desfaz a transação inteira por conta própria.
        if ($this->transactionLevel > 0 && !$this->pdo->inTransaction()) {
            $this->transactionLevel = 0;
            $this->transactionBase  = 0;
        }

        return $this->transactionLevel;
    }

    /** Nível da transação do teste (0 fora do teste). */
    public function transaction_base(): int
    {
        return $this->transactionBase;
    }

    /**
     * Abre a transação do teste: tudo o que o teste gravar é desfeito em
     * rollback_test_transaction(). Usado por testing\refresh_database.
     */
    public function begin_test_transaction(): void
    {
        $this->beginTransaction();
        $this->transactionBase = $this->transactionLevel;
    }

    /** Desfaz a transação do teste e as que o app deixou abertas. */
    public function rollback_test_transaction(): void
    {
        $this->transactionBase = 0;

        while ($this->transaction_level() > 0) {
            $this->rollBack();
        }
    }

    /**
     * Roda o callback numa transação (ou num savepoint, se já houver uma aberta).
     * Em exceção desfaz o nível dela e relança.
     *
     * @param int $attempts Quantas vezes tentar quando o erro é deadlock (só a
     *                      transação de fora repete; dentro de outra, o erro sobe).
     */
    public function transaction(callable $callback, int $attempts = 1): mixed
    {
        $attempts = max(1, $attempts);

        for ($attempt = 1; ; $attempt++) {
            $outer = $this->transaction_level() === 0;

            try {
                return $this->run_transaction_once($callback, $outer);
            } catch (\Throwable $e) {
                $retry = $outer && $attempt < $attempts && self::caused_by_deadlock($e, $this->transaction_driver());

                if (!$retry) {
                    throw $e;
                }

                log::warning('Deadlock: a transação será repetida', [
                    'attempt'  => $attempt,
                    'attempts' => $attempts,
                    'message'  => $e->getMessage(),
                ]);

                // Espera curta e crescente para o outro processo terminar.
                usleep(random_int(5, 25) * 1000 * $attempt);
            }
        }
    }

    /** Abre a transação ou, se já houver uma, um savepoint. */
    public function beginTransaction(): bool
    {
        $level = $this->transaction_level();

        if ($level === 0) {
            $ok = $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec($this->savepoint_sql('create', $level + 1));
            $ok = true;
        }

        $this->transactionLevel = $level + 1;

        return $ok;
    }

    /** Confirma o nível atual: o de fora faz COMMIT; um savepoint só é liberado. */
    public function commit(): bool
    {
        $level = $this->transaction_level();

        if ($level <= 1) {
            $ok                     = $this->pdo->commit();
            $this->transactionLevel = 0;

            if ($ok) {
                connection::run_after_commit($this->after_commit_scope());
            } else {
                connection::clear_after_commit($this->after_commit_scope());
            }

            return $ok;
        }

        $release = $this->savepoint_sql('release', $level);

        if ($release !== null) {
            $this->pdo->exec($release);
        }

        $this->transactionLevel = $level - 1;

        // De volta à transação do teste: para o app, este foi o commit de fora.
        if ($this->transactionLevel <= $this->transactionBase) {
            connection::run_after_commit($this->after_commit_scope());
        } else {
            connection::merge_after_commit_level($level, $this->after_commit_scope());
        }

        return true;
    }

    /** Desfaz o nível atual: o de fora faz ROLLBACK; um savepoint volta até ele. */
    public function rollBack(): bool
    {
        $level = $this->transaction_level();

        if ($level <= 1) {
            $ok = $this->pdo->inTransaction() ? $this->pdo->rollBack() : true;
            $this->transactionLevel = 0;
            connection::clear_after_commit($this->after_commit_scope());

            return $ok;
        }

        $this->transactionLevel = $level - 1;
        connection::discard_after_commit_level($level, $this->after_commit_scope());
        $this->pdo->exec($this->savepoint_sql('rollback', $level));

        return true;
    }

    /**
     * Uma tentativa: abre, roda, confirma; em erro desfaz e relança.
     */
    private function run_transaction_once(callable $callback, bool $outer): mixed
    {
        $applied = $outer ? $this->before_outer_transaction() : false;

        try {
            $this->beginTransaction();

            try {
                $result = $callback();
                $this->commit();

                return $result;
            } catch (\Throwable $e) {
                $this->rollback_after_error($e, $outer);

                throw $outer ? $this->normalize_transaction_exception($e) : $e;
            }
        } finally {
            if ($applied) {
                $this->after_outer_transaction();
            }
        }
    }

    /**
     * Desfaz depois de um erro. Se nem o rollback do savepoint funcionar (transação
     * condenada no SQL Server, desfeita no MySQL), a exceção original é a que sobe.
     */
    private function rollback_after_error(\Throwable $e, bool $outer): void
    {
        try {
            $this->rollBack();
        } catch (\Throwable $rollbackError) {
            log::warning('Rollback do savepoint falhou; a transação de fora decide', [
                'message' => $rollbackError->getMessage(),
            ]);
        }

        if ($outer) {
            log::error('Transaction falhou e foi revertida', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
        }
    }

    /**
     * SQL do savepoint no dialeto do banco.
     *
     * @param 'create'|'release'|'rollback' $action
     * @return string|null null quando o banco não tem RELEASE (SQL Server).
     */
    private function savepoint_sql(string $action, int $level): ?string
    {
        $name     = 'mucrm_sp_' . $level;
        $sqlServer = in_array($this->transaction_driver(), ['sqlsrv', 'dblib'], true);

        return match ($action) {
            'create'   => $sqlServer ? "SAVE TRANSACTION {$name}" : "SAVEPOINT {$name}",
            'rollback' => $sqlServer ? "ROLLBACK TRANSACTION {$name}" : "ROLLBACK TO SAVEPOINT {$name}",
            'release'  => $sqlServer ? null : "RELEASE SAVEPOINT {$name}",
        };
    }

    /** Conexão dona dos callbacks de after_commit. */
    private function after_commit_scope(): string
    {
        return method_exists($this, 'connection_name') ? $this->connection_name() : 'default';
    }

    /** Driver real do PDO de escrita. */
    private function transaction_driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /**
     * O erro é de deadlock ou de serialização, que vale repetir?
     *
     *   SQLSTATE 40001: serialização/deadlock (MySQL 1213, SQL Server 1205, PostgreSQL)
     *   SQLSTATE 40P01: deadlock no PostgreSQL
     */
    public static function caused_by_deadlock(\Throwable $e, string $driver): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (!$current instanceof PDOException) {
                continue;
            }

            $state = (string) ($current->errorInfo[0] ?? $current->getCode());
            $code  = (int) ($current->errorInfo[1] ?? 0);

            if (in_array($state, ['40001', '40P01'], true)) {
                return true;
            }

            if ($driver === 'mysql' && $code === 1213) {
                return true;
            }

            if (in_array($driver, ['sqlsrv', 'dblib'], true) && $code === 1205) {
                return true;
            }

            if (stripos($current->getMessage(), 'deadlock') !== false) {
                return true;
            }
        }

        return false;
    }

    /** Gancho antes da transação de fora (ex.: lock timeout). true = desfazer depois. */
    protected function before_outer_transaction(): bool
    {
        return false;
    }

    /** Gancho depois da transação de fora, quando before_outer_transaction() aplicou algo. */
    protected function after_outer_transaction(): void
    {
    }

    /** Troca a exceção que sobe da transação de fora (ex.: lock timeout amigável). */
    protected function normalize_transaction_exception(\Throwable $e): \Throwable
    {
        return $e;
    }
}
