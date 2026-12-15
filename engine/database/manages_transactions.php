<?php

namespace MUCRM\engine\database;

use MUCRM\engine\support\log;
use PDO;
use PDOException;

/**
 * Nested transactions: the first one opens a real transaction and the inner ones
 * become SAVEPOINTs. Used by the connection proxy (and by the test proxy).
 *
 *   DB::transaction(function () {
 *       pedido::create([...]);
 *
 *       DB::transaction(function () {      // savepoint: the stock service opens its own
 *           estoque::baixar(...);
 *       });
 *   });
 *
 *   DB::transaction($callback, attempts: 3); // retries if the database picks this
 *                                            // transaction as the deadlock victim
 *
 * An error inside a nested transaction rolls back only to its savepoint and rethrows
 * the exception. If nobody catches it, the outer one rolls back the rest. connection::after_commit()
 * (the queue outbox) runs only on the outer transaction's commit; rolling back a
 * nested one discards the callbacks it scheduled.
 *
 * The class using this trait needs a $pdo property (the write PDO). If it has
 * connection_name(), after_commit is kept separate per connection.
 */
trait manages_transactions
{
    /** 0 = no transaction; 1 = the outer one; 2+ = savepoints. */
    private int $transactionLevel = 0;

    /**
     * Level that counts as "no transaction" for after_commit. It is 0, except in a
     * feature test: there the test transaction (rolled back at the end) is level 1, and
     * the app transaction's commit, which becomes a savepoint, still runs its after_commit callbacks.
     */
    private int $transactionBase = 0;

    /** Current level (0 with no transaction). */
    public function transaction_level(): int
    {
        // A deadlock on MySQL rolls back the whole transaction on its own.
        if ($this->transactionLevel > 0 && !$this->pdo->inTransaction()) {
            $this->transactionLevel = 0;
            $this->transactionBase  = 0;
        }

        return $this->transactionLevel;
    }

    /** Level of the test transaction (0 outside a test). */
    public function transaction_base(): int
    {
        return $this->transactionBase;
    }

    /**
     * Opens the test transaction: everything the test writes is undone in
     * rollback_test_transaction(). Used by testing\refresh_database.
     */
    public function begin_test_transaction(): void
    {
        $this->beginTransaction();
        $this->transactionBase = $this->transactionLevel;
    }

    /** Rolls back the test transaction and any the app left open. */
    public function rollback_test_transaction(): void
    {
        $this->transactionBase = 0;

        while ($this->transaction_level() > 0) {
            $this->rollBack();
        }
    }

    /**
     * Runs the callback in a transaction (or a savepoint, if one is already open).
     * On exception it rolls back that level and rethrows.
     *
     * @param int $attempts How many times to try when the error is a deadlock (only the
     *                      outer transaction retries; inside another, the error bubbles up).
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

                // A short, growing wait so the other process can finish.
                usleep(random_int(5, 25) * 1000 * $attempt);
            }
        }
    }

    /** Opens the transaction or, if one is already open, a savepoint. */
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

    /** Commits the current level: the outer one does COMMIT; a savepoint is only released. */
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

        // Back at the test transaction: for the app, this was the outer commit.
        if ($this->transactionLevel <= $this->transactionBase) {
            connection::run_after_commit($this->after_commit_scope());
        } else {
            connection::merge_after_commit_level($level, $this->after_commit_scope());
        }

        return true;
    }

    /** Rolls back the current level: the outer one does ROLLBACK; a savepoint rolls back to itself. */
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
     * One attempt: open, run, commit; on error, roll back and rethrow.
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
     * Rolls back after an error. If even the savepoint rollback fails (a doomed
     * transaction on SQL Server, already undone on MySQL), the original exception is the one that bubbles up.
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
     * Savepoint SQL in the database's dialect.
     *
     * @param 'create'|'release'|'rollback' $action
     * @return string|null null when the database has no RELEASE (SQL Server).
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

    /** Connection that owns the after_commit callbacks. */
    private function after_commit_scope(): string
    {
        return method_exists($this, 'connection_name') ? $this->connection_name() : 'default';
    }

    /** Real driver of the write PDO. */
    private function transaction_driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /**
     * Is the error a deadlock or a serialization failure, worth a retry?
     *
     *   SQLSTATE 40001: serialization/deadlock (MySQL 1213, SQL Server 1205, PostgreSQL)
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

    /** Hook before the outer transaction (lock timeout, for example). true = undo it afterwards. */
    protected function before_outer_transaction(): bool
    {
        return false;
    }

    /** Hook after the outer transaction, when before_outer_transaction() applied something. */
    protected function after_outer_transaction(): void
    {
    }

    /** Replaces the exception that bubbles out of the outer transaction (a friendly lock timeout, for example). */
    protected function normalize_transaction_exception(\Throwable $e): \Throwable
    {
        return $e;
    }
}
