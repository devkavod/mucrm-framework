<?php

namespace MUCRM\engine\database;

use MUCRM\engine\support\log;
use PDO;
use PDOException;

/**
 * A transaction inside another: the first one opens a real transaction and the inner ones
 * become SAVEPOINTs (points to go back to). Used by the connection proxy (and by the test proxy).
 *
 *   DB::transaction(function () {
 *       pedido::create([...]);
 *
 *       DB::transaction(function () {      // savepoint: the stock service opens its own
 *           estoque::baixar(...);
 *       });
 *   });
 *
 *   DB::transaction($callback, attempts: 3); // tries again if the database cancels it because
 *                                            // of a deadlock (two transactions waiting for each other)
 *
 * An error in an inner transaction undoes only what it did and throws the exception
 * again. If nobody catches it, the outer one undoes the rest. What was scheduled with
 * connection::after_commit() (jobs for Redis, for example) runs only after the outer commit;
 * undoing an inner transaction drops what it scheduled.
 *
 * The class using this trait needs a $pdo property (the write PDO). If it has
 * connection_name(), each connection has its own after_commit list.
 */
trait manages_transactions
{
    /** 0 = no transaction; 1 = the outer one; 2 or more = savepoints inside it. */
    private int $transactionLevel = 0;

    /**
     * Level that counts as "no transaction" for after_commit. It is 0, except in a
     * feature test: there, level 1 is the test transaction (undone at the end), and the
     * app's own transaction is a savepoint whose commit must still run after_commit.
     */
    private int $transactionBase = 0;

    /**
     * Set when an error in an inner transaction made the database undo the outer one too
     * (a deadlock does that). While it is set, no other query runs: a write now would be
     * saved alone, without the rows that were undone.
     */
    private ?\Throwable $broken = null;

    /** A commit just happened and its after_commit callbacks still have to run. */
    private bool $callbacksDue = false;

    /** Current level (0 with no transaction). */
    public function transaction_level(): int
    {
        // After a deadlock, MySQL undoes the whole transaction by itself.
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
        $this->broken          = null;

        while ($this->transaction_level() > 0) {
            $this->rollBack();
        }
    }

    /**
     * Runs the callback in a transaction (or in a savepoint, if one is already open).
     * If there is an exception, undoes that level and throws it again.
     *
     * The after_commit functions run after the commit and are not part of the attempts: an error
     * in one of them reaches the caller, but the data is already saved and is not written twice.
     *
     * @param int $attempts How many times to try when the error is a deadlock. Only the outer
     *                      transaction tries again; an inner one just throws the error.
     */
    public function transaction(callable $callback, int $attempts = 1): mixed
    {
        $this->assert_not_broken();

        $attempts = max(1, $attempts);

        for ($attempt = 1; ; $attempt++) {
            $outer = $this->transaction_level() === 0;

            try {
                $result = $this->run_transaction_once($callback, $outer);
                break;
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

                // A short wait, longer at each attempt, so the other process can finish.
                usleep(random_int(5, 25) * 1000 * $attempt);
            }
        }

        $this->run_due_callbacks();

        return $result;
    }

    /** Opens the transaction or, if one is already open, a savepoint. */
    public function beginTransaction(): bool
    {
        $this->assert_not_broken();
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

    /** Ends the current level: the outer one saves everything (COMMIT); a savepoint is only closed. */
    public function commit(): bool
    {
        $ok = $this->commit_level();

        $this->run_due_callbacks();

        return $ok;
    }

    /** The commit itself, without running the after_commit callbacks. */
    private function commit_level(): bool
    {
        $this->assert_not_broken();

        $level = $this->transaction_level();

        if ($level <= 1) {
            $ok                     = $this->pdo->commit();
            $this->transactionLevel = 0;

            if ($ok) {
                $this->callbacksDue = true;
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

        // Only the test transaction is left: for the app, this was the final commit.
        if ($this->transactionLevel <= $this->transactionBase) {
            $this->callbacksDue = true;
        } else {
            connection::merge_after_commit_level($level, $this->after_commit_scope());
        }

        return true;
    }

    private function run_due_callbacks(): void
    {
        if ($this->callbacksDue) {
            $this->callbacksDue = false;
            connection::run_after_commit($this->after_commit_scope());
        }
    }

    /** Throws an error if the database has already undone the whole transaction. */
    protected function assert_not_broken(): void
    {
        if ($this->broken !== null) {
            throw new \RuntimeException(
                'O banco desfez a transação inteira por causa de um erro na transação aninhada, e nada mais pode ser gravado nela: '
                . $this->broken->getMessage(),
                0,
                $this->broken
            );
        }
    }

    /** Undoes the current level: the outer one undoes everything; a savepoint only what came after it. */
    public function rollBack(): bool
    {
        $level = $this->transaction_level();

        if ($level <= 1) {
            $this->broken = null;
            $this->reopen_undone_transaction();

            $ok = $this->pdo->inTransaction() ? $this->pdo->rollBack() : true;
            $this->transactionLevel = 0;
            connection::clear_after_commit($this->after_commit_scope());

            return $ok;
        }

        $this->transactionLevel = $level - 1;
        connection::discard_after_commit_level($level, $this->after_commit_scope());

        // The database already removed the savepoint together with the transaction.
        if ($this->broken !== null) {
            return true;
        }

        $this->pdo->exec($this->savepoint_sql('rollback', $level));

        return true;
    }

    /**
     * FreeTDS (dblib): after a deadlock the database already undid the transaction, but PHP still thinks
     * it is open, and rollBack() makes PHP itself crash. An empty transaction is opened in its place, so
     * rollBack() has something to undo.
     */
    private function reopen_undone_transaction(): void
    {
        if ($this->transaction_driver() !== 'dblib' || !$this->pdo->inTransaction()) {
            return;
        }

        $statement = $this->pdo->query('SELECT @@TRANCOUNT');
        $open      = (int) $statement->fetchColumn();
        $statement->closeCursor();

        if ($open === 0) {
            $this->pdo->exec('BEGIN TRANSACTION');
        }
    }

    /**
     * One attempt: opens, runs and commits; on an error, undoes and throws it again.
     */
    private function run_transaction_once(callable $callback, bool $outer): mixed
    {
        $applied = $outer ? $this->before_outer_transaction() : false;

        try {
            $this->beginTransaction();
            $level = $this->transactionLevel;

            try {
                if ($outer) {
                    $this->after_outer_begin();
                }

                $result = $callback();
                $this->commit_level();

                return $result;
            } catch (\Throwable $e) {
                $undone = $this->rollback_after_error($e, $outer);

                // The savepoint does not exist anymore: the database undid the outer transaction too.
                if (!$outer && (!$undone || $this->transactionLevel !== $level - 1)) {
                    $this->broken ??= $e;
                }

                throw $outer ? $this->normalize_transaction_exception($e) : $e;
            }
        } finally {
            if ($outer) {
                $this->broken = null;
            }

            if ($applied) {
                $this->after_outer_transaction();
            }
        }
    }

    /**
     * Undoes after an error. If this also fails (the database may have undone the transaction
     * already), the exception that reaches the caller is still the first one.
     *
     * @return bool false when the rollback failed.
     */
    private function rollback_after_error(\Throwable $e, bool $outer): bool
    {
        $undone = true;

        try {
            $this->rollBack();
        } catch (\Throwable $rollbackError) {
            $undone = false;

            log::warning('Rollback do savepoint falhou; a transação de fora será desfeita', [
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

        return $undone;
    }

    /**
     * SQL of the savepoint, in the way each database writes it.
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

    /** Name of the connection that the after_commit functions belong to. */
    private function after_commit_scope(): string
    {
        return method_exists($this, 'connection_name') ? $this->connection_name() : 'default';
    }

    /** Driver of the write PDO. */
    private function transaction_driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /**
     * Did the database cancel the transaction because of another one at the same moment? Then it is worth trying again.
     *
     *   SQLSTATE 40001: deadlock or conflict (MySQL 1213, SQL Server 1205, PostgreSQL)
     *   SQLSTATE 40P01: deadlock on PostgreSQL
     *   1020:           MariaDB 11.6+, the row changed after this transaction first read the data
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

            if ($driver === 'mysql' && in_array($code, [1213, 1020], true)) {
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

    /** Called before the outer transaction (sets the lock timeout, for example). Return true to have after_outer_transaction() called later. */
    protected function before_outer_transaction(): bool
    {
        return false;
    }

    /** Called right after the outer transaction starts, for settings that end together with it. */
    protected function after_outer_begin(): void
    {
    }

    /** Called after the outer transaction, when before_outer_transaction() returned true. */
    protected function after_outer_transaction(): void
    {
    }

    /** Lets the class change the exception of the outer transaction (into a clearer message, for example). */
    protected function normalize_transaction_exception(\Throwable $e): \Throwable
    {
        return $e;
    }
}
