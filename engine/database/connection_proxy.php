<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\support\log;
use PDO;
use PDOException;

/**
 * One database connection: the object the ORM, the query builder, and the DB facade use.
 *
 * Each named connection (system.database.connections) has its own proxy, with its own
 * driver, SQL grammar, replicas (read-only copies of the database) and lock timeout:
 *
 *   DB::table('customers')->get();                        // default connection
 *   DB::connection('erp')->table('TB_CLIENTES')->get();   // another connection
 *   DB::connection('erp')->transaction(fn () => ...);     // a transaction on ERP only
 *
 * prepare() and query() choose the read or the write database by looking at the SQL; inside a
 * transaction everything goes to the primary (the main database). Methods that do not exist
 * here are called on the write PDO.
 */
final class connection_proxy
{
    use manages_transactions;

    /** Something was already written: reads stay on the primary, because a replica takes a moment to receive it. */
    private bool $wrote = false;

    /** Receives the SQL of the writes while --pretend is on (null = off). */
    private static ?\Closure $pretendRecorder = null;

    /**
     * @param PDO           $pdo           Write PDO (primary).
     * @param array<int, PDO|\Closure> $reads         Read PDOs, or closures that open one on the first read; empty = the primary.
     * @param string        $driver        mysql, sqlsrv, dblib, or pgsql.
     * @param string        $name          Connection name ('default' for the default one).
     * @param \Closure|null $repair        Fixes a SQL Server table created with ANSI_NULLS off (tries once).
     * @param int           $lockTimeoutMs Max wait for a lock inside a transaction; 0 turns it off.
     */
    public function __construct(
        private readonly PDO $pdo,
        private array $reads,
        private readonly string $driver,
        private readonly string $name = 'default',
        private readonly ?\Closure $repair = null,
        private readonly int $lockTimeoutMs = 0
    ) {
    }

    /** Connection name ('default' for the default one). */
    public function connection_name(): string
    {
        return $this->name;
    }

    /** Driver of this connection (mysql, sqlsrv, dblib, pgsql). */
    public function driver_name(): string
    {
        return $this->driver;
    }

    /**
     * Turns --pretend on (or off, with null) for every connection: writes are handed to
     * $recorder and do not run; reads still run. SQL sent straight to getPdo() is not covered.
     *
     * @param \Closure(string): void|null $recorder
     */
    public static function pretend(?\Closure $recorder): void
    {
        self::$pretendRecorder = $recorder;
    }

    /** From now on, reads go to the primary too (migrations, for example). */
    public function use_write_connection(): self
    {
        $this->wrote = true;

        return $this;
    }

    /** Lets reads go to the replicas again: a new request or a new job started. */
    public function forget_writes(): void
    {
        $this->wrote = false;
    }

    /** Another connection by name: DB::connection('erp'). */
    public function connection(?string $name = null): self
    {
        return connection::get_instance($name);
    }

    /** Write PDO (primary). */
    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /** Read PDO (a replica, or the same as the primary). */
    public function getReadPdo(): PDO
    {
        return $this->pick_read();
    }

    /** The object that writes SQL in the way of this connection's database. */
    public function grammar(): object
    {
        return match ($this->driver) {
            'mysql' => new \MUCRM\engine\eloquent\query\mysql_grammar(
                \MUCRM\engine\eloquent\query\mysql_grammar::supports_skip_locked(
                    (string) $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION)
                )
            ),
            'pgsql' => new \MUCRM\engine\eloquent\query\postgre_grammar(),
            'sqlsrv', 'dblib' => new \MUCRM\engine\eloquent\query\sql_server_grammar(),
            default => throw new \RuntimeException("grammar não suportado para driver {$this->driver}"),
        };
    }

    /** Query builder for the table; results are stdClass objects. */
    public function table(string $table): builder
    {
        return new builder($this, $table, \stdClass::class);
    }

    /**
     * Creates a piece of SQL that goes into the query as it is, without escaping. Never put user input in it.
     *
     * @param string $value SQL expression (e.g. "SUM(price) as total").
     */
    public function raw(string $value): \MUCRM\engine\eloquent\query\expression
    {
        return new \MUCRM\engine\eloquent\query\expression($value);
    }

    /**
     * Runs SQL with its values sent separately (INSERT, UPDATE, DELETE or a table change).
     */
    public function statement(string $sql, array $bindings = []): bool
    {
        return $this->attempt(function () use ($sql, $bindings): bool {
            $statement = $this->prepare($sql);

            return $statement !== false && $statement->execute(array_values($bindings));
        });
    }

    /**
     * Runs SQL without prepare, for when the driver needs it (several commands at once, for example).
     */
    public function unprepared(string $sql): bool
    {
        return $this->attempt(fn (): bool => $this->exec($sql) !== false);
    }

    /**
     * Runs a SELECT with its values sent separately and returns a list of objects.
     *
     * @param bool $primary Reads from the primary even when there are replicas.
     * @return list<object>
     */
    public function select(string $sql, array $bindings = [], bool $primary = false): array
    {
        $statement = $primary
            ? connection::trace_statement($this->pdo->prepare($sql), $sql)
            : $this->prepare($sql);

        if ($statement === false) {
            return [];
        }

        $statement->execute(array_values($bindings));

        $rows = $statement->fetchAll(PDO::FETCH_OBJ);

        return is_array($rows) ? $rows : [];
    }

    /** Whether a transaction is open. */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Prepares the SQL on the read or on the write database, depending on what it does.
     */
    public function prepare(string $query, array $options = []): \PDOStatement|traced_statement|pretend_statement|false
    {
        $this->assert_not_broken();

        if ($this->pretended($query)) {
            return new pretend_statement();
        }
        $stmt = $this->pdo_for_sql($query)->prepare($query, $options);

        return connection::trace_statement($stmt, $query);
    }

    /** Runs the SQL directly, on the read or on the write database, depending on what it does. */
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|pretend_statement|false
    {
        $this->assert_not_broken();

        if ($this->pretended($query)) {
            return new pretend_statement();
        }
        return connection::measure_query(
            $query,
            function () use ($query, $fetchMode, $fetchModeArgs) {
                $pdo = $this->pdo_for_sql($query);

                if ($fetchMode === null) {
                    return $pdo->query($query);
                }

                return $pdo->query($query, $fetchMode, ...$fetchModeArgs);
            }
        );
    }

    /** Runs the SQL on the write database and returns how many rows changed. */
    public function exec(string $statement): int|false
    {
        $this->assert_not_broken();

        if ($this->pretended($statement)) {
            return 0;
        }

        $this->wrote = true;

        return $this->driver === 'dblib' ? $this->exec_dblib($statement) : $this->pdo->exec($statement);
    }

    /**
     * Runs the SQL and reads every answer. With several commands at once, FreeTDS only shows an error of
     * the second one when its answer is read; unread, it also blocks the next command.
     */
    private function exec_dblib(string $statement): int
    {
        $result = $this->pdo->query($statement);
        $rows   = $result->rowCount();

        try {
            while ($result->nextRowset()) {
                $rows = max($rows, $result->rowCount());
            }
        } finally {
            $result->closeCursor();
        }

        return max(0, $rows);
    }

    /** Calls on the write PDO the methods that do not exist here. */
    public function __call(string $method, array $args): mixed
    {
        return $this->pdo->{$method}(...$args);
    }

    // Transaction: methods called by manages_transactions

    /**
     * Sets how long the outermost transaction may wait for a locked row.
     *
     * SQL Server: SET LOCK_TIMEOUT {ms}
     * MySQL:      innodb_lock_wait_timeout {s}
     */
    protected function before_outer_transaction(): bool
    {
        if ($this->lockTimeoutMs <= 0) {
            return false;
        }

        try {
            if (in_array($this->driver, ['sqlsrv', 'dblib'], true)) {
                // In ms. SQL Server's default is -1 (wait forever).
                $this->pdo->exec('SET LOCK_TIMEOUT ' . $this->lockTimeoutMs);

                return true;
            }

            if ($this->driver === 'mysql') {
                $seconds = max(1, (int) ceil($this->lockTimeoutMs / 1000));
                // Keeps the previous value in a MySQL variable, for after_outer_transaction() to put back.
                $this->pdo->exec(
                    'SET @mucrm_lock_wait = @@SESSION.innodb_lock_wait_timeout, SESSION innodb_lock_wait_timeout = ' . $seconds
                );

                return true;
            }
        } catch (\Throwable $e) {
            log::warning('Não foi possível aplicar lock timeout', [
                'connection' => $this->name,
                'driver'     => $this->driver,
                'message'    => $e->getMessage(),
            ]);
        }

        return false;
    }

    /** Puts back the lock wait that the connection had before the transaction. */
    protected function after_outer_transaction(): void
    {
        try {
            if (in_array($this->driver, ['sqlsrv', 'dblib'], true)) {
                $this->pdo->exec('SET LOCK_TIMEOUT -1');
            } elseif ($this->driver === 'mysql') {
                $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = @mucrm_lock_wait');
            }
        } catch (\Throwable) {
            // After a timeout the connection may already be closed: nothing to put back.
        }
    }

    /** PostgreSQL: sets the lock wait with SET LOCAL, which ends together with the transaction. */
    protected function after_outer_begin(): void
    {
        if ($this->driver === 'pgsql' && $this->lockTimeoutMs > 0) {
            $this->pdo->exec('SET LOCAL lock_timeout = ' . $this->lockTimeoutMs);
        }
    }

    /** Changes a lock wait error into one with a clear message; other errors stay as they are. */
    protected function normalize_transaction_exception(\Throwable $e): \Throwable
    {
        // Without a lock timeout (test connection, for example), the error stays as it came.
        if ($this->lockTimeoutMs <= 0 || !$this->is_lock_timeout($e)) {
            return $e;
        }

        return new \RuntimeException(
            "Lock timeout: outra operação está usando este registro e a espera passou de {$this->lockTimeoutMs}ms. "
            . 'Atualize a página e tente novamente (evite clicar várias vezes).',
            1205,
            $e
        );
    }

    private function is_lock_timeout(\Throwable $e): bool
    {
        $code = (int) $e->getCode();
        $msg  = strtolower($e->getMessage());

        // Lock wait codes: 1222 on SQL Server, 1205 on MySQL; PostgreSQL has its own.
        if (in_array($code, [1222, 1205], true)) {
            return true;
        }

        if ($e instanceof PDOException && isset($e->errorInfo[1])) {
            if (in_array((int) $e->errorInfo[1], [1222, 1205], true)) {
                return true;
            }
        }

        return str_contains($msg, 'lock request time out')
            || str_contains($msg, 'lock wait timeout')
            || str_contains($msg, 'could not obtain lock')
            || str_contains($msg, 'due to lock timeout')
            || str_contains($msg, 'deadlock');
    }

    // Internals

    /**
     * Runs the statement. If SQL Server refuses an index because the table was created with
     * ANSI_NULLS off, creates the table again with the option on and tries once more.
     */
    private function attempt(callable $run): mixed
    {
        try {
            return $run();
        } catch (PDOException $exception) {
            if ($this->repair === null || !($this->repair)($this->pdo, $exception)) {
                throw $exception;
            }

            return $run();
        }
    }

    private function pick_read(): PDO
    {
        while (!$this->wrote && $this->reads !== []) {
            $index = array_rand($this->reads);

            if ($this->reads[$index] instanceof PDO) {
                return $this->reads[$index];
            }

            try {
                return $this->reads[$index] = ($this->reads[$index])();
            } catch (PDOException $e) {
                log::error('Réplica de leitura fora do ar: a leitura vai para outra réplica ou para o principal', [
                    'connection' => $this->name,
                    'message'    => $e->getMessage(),
                ]);

                unset($this->reads[$index]);
            }
        }

        return $this->pdo;
    }

    private function pdo_for_sql(string $sql): PDO
    {
        if (!connection::is_read_sql($sql)) {
            $this->wrote = true;
        }

        return $this->pdo->inTransaction() ? $this->pdo : $this->pick_read();
    }

    /** With --pretend on, records the write and returns true: it must not run. */
    private function pretended(string $sql): bool
    {
        if (self::$pretendRecorder === null || connection::is_read_sql($sql)) {
            return false;
        }

        (self::$pretendRecorder)(trim($sql));

        return true;
    }
}
