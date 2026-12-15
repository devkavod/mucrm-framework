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
 * driver, grammar, replicas, and lock timeout:
 *
 *   DB::table('customers')->get();                        // default connection
 *   DB::connection('erp')->table('TB_CLIENTES')->get();   // another connection
 *   DB::connection('erp')->transaction(fn () => ...);     // a transaction on ERP only
 *
 * prepare() and query() pick read or write from the SQL; inside a transaction everything
 * goes to the primary. Methods the proxy does not define are forwarded to the write PDO.
 */
final class connection_proxy
{
    use manages_transactions;

    /**
     * @param PDO           $pdo           Write PDO (primary).
     * @param list<PDO>     $reads         Read PDOs; empty = the primary.
     * @param string        $driver        mysql, sqlsrv, dblib, or pgsql.
     * @param string        $name          Connection name ('default' for the default one).
     * @param \Closure|null $repair        SQL Server ANSI_NULLS repair (one attempt).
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

    /** SQL grammar for this connection's driver. */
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
     * Creates a raw SQL expression, inserted into the query without escaping.
     *
     * @param string $value SQL expression (e.g. "SUM(price) as total").
     */
    public function raw(string $value): \MUCRM\engine\eloquent\query\expression
    {
        return new \MUCRM\engine\eloquent\query\expression($value);
    }

    /**
     * Runs SQL with bindings (parameterized INSERT/UPDATE/DELETE/DDL).
     */
    public function statement(string $sql, array $bindings = []): bool
    {
        return $this->attempt(function () use ($sql, $bindings): bool {
            $statement = $this->prepare($sql);

            return $statement !== false && $statement->execute(array_values($bindings));
        });
    }

    /**
     * Runs SQL without prepare (multi-statement DDL when the driver requires it).
     */
    public function unprepared(string $sql): bool
    {
        return $this->attempt(function () use ($sql): bool {
            return $this->pdo->exec($sql) !== false;
        });
    }

    /**
     * SELECT with bindings; returns a list of objects.
     *
     * @return list<object>
     */
    public function select(string $sql, array $bindings = []): array
    {
        $statement = $this->prepare($sql);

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
     * prepare() picks read or write from the SQL.
     */
    public function prepare(string $query, array $options = []): \PDOStatement|traced_statement|false
    {
        $stmt = $this->pdo_for_sql($query)->prepare($query, $options);

        return connection::trace_statement($stmt, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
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

    public function exec(string $statement): int|false
    {
        return $this->pdo->exec($statement);
    }

    /** Forwards methods the proxy does not define to the write PDO. */
    public function __call(string $method, array $args): mixed
    {
        return $this->pdo->{$method}(...$args);
    }

    // Transaction: hooks from manages_transactions

    /**
     * Lock timeout on the outer transaction.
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
                // ms — SQL Server's default is -1 (infinite)
                $this->pdo->exec('SET LOCK_TIMEOUT ' . $this->lockTimeoutMs);

                return true;
            }

            if ($this->driver === 'mysql') {
                $seconds = max(1, (int) ceil($this->lockTimeoutMs / 1000));
                $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $seconds);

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

    protected function after_outer_transaction(): void
    {
        try {
            if (in_array($this->driver, ['sqlsrv', 'dblib'], true)) {
                $this->pdo->exec('SET LOCK_TIMEOUT -1');
            } elseif ($this->driver === 'mysql') {
                $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 50');
            }
        } catch (\Throwable) {
            // The connection may already be gone after a timeout — ignore.
        }
    }

    protected function normalize_transaction_exception(\Throwable $e): \Throwable
    {
        // With no lock timeout (the test connection, for example), the error bubbles up as it came.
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

        // SQL Server 1222 | MySQL 1205 | Postgres lock timeouts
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
            || str_contains($msg, 'deadlock');
    }

    // Internals

    /**
     * If SQL Server rejects the index because the table was created with ANSI_NULLS
     * off, rebuilds the table on the current session (which has the option on)
     * and tries the statement again. Once.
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
        if ($this->reads === []) {
            return $this->pdo;
        }

        return $this->reads[array_rand($this->reads)];
    }

    private function pdo_for_sql(string $sql): PDO
    {
        if ($this->pdo->inTransaction()) {
            return $this->pdo;
        }

        return connection::is_read_sql($sql) ? $this->pick_read() : $this->pdo;
    }
}
