<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\support\log;
use PDO;
use PDOException;

/**
 * Uma conexão com o banco: o objeto que o ORM, o Query builder e a facade DB usam.
 *
 * Cada conexão nomeada (system.database.connections) tem o seu proxy, com o próprio
 * driver, a própria gramática, as próprias réplicas e o próprio lock timeout:
 *
 *   DB::table('customers')->get();                        // conexão padrão
 *   DB::connection('erp')->table('TB_CLIENTES')->get();   // outra conexão
 *   DB::connection('erp')->transaction(fn () => ...);     // transação só no ERP
 *
 * prepare()/query() escolhem leitura ou escrita pelo SQL; dentro de transação tudo vai
 * para o primário. Os métodos que o proxy não tem vão para o PDO de escrita.
 */
final class connection_proxy
{
    use manages_transactions;

    /**
     * @param PDO           $pdo           PDO de escrita (primário).
     * @param list<PDO>     $reads         PDOs de leitura; vazio = o primário.
     * @param string        $driver        mysql, sqlsrv, dblib ou pgsql.
     * @param string        $name          Nome da conexão ('default' para a padrão).
     * @param \Closure|null $repair        Conserto do ANSI_NULLS do SQL Server (uma tentativa).
     * @param int           $lockTimeoutMs Espera máxima por lock na transação; 0 desliga.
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

    /** Nome da conexão ('default' para a padrão). */
    public function connection_name(): string
    {
        return $this->name;
    }

    /** Driver desta conexão (mysql, sqlsrv, dblib, pgsql). */
    public function driver_name(): string
    {
        return $this->driver;
    }

    /** Outra conexão pelo nome: DB::connection('erp'). */
    public function connection(?string $name = null): self
    {
        return connection::get_instance($name);
    }

    /** PDO de escrita (primário). */
    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /** PDO de leitura (réplica ou o mesmo do primário). */
    public function getReadPdo(): PDO
    {
        return $this->pick_read();
    }

    /** Gramática SQL do driver desta conexão. */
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

    /** Query builder para a tabela; os resultados são objetos stdClass. */
    public function table(string $table): builder
    {
        return new builder($this, $table, \stdClass::class);
    }

    /**
     * Cria uma expressão SQL bruta, inserida na query sem escape.
     *
     * @param string $value Expressão SQL (ex: "SUM(price) as total").
     */
    public function raw(string $value): \MUCRM\engine\eloquent\query\expression
    {
        return new \MUCRM\engine\eloquent\query\expression($value);
    }

    /**
     * Executa SQL com bindings (INSERT/UPDATE/DELETE/DDL parametrizado).
     */
    public function statement(string $sql, array $bindings = []): bool
    {
        return $this->attempt(function () use ($sql, $bindings): bool {
            $statement = $this->prepare($sql);

            return $statement !== false && $statement->execute(array_values($bindings));
        });
    }

    /**
     * Executa SQL sem prepare (DDL multi-statement quando o driver exige).
     */
    public function unprepared(string $sql): bool
    {
        return $this->attempt(function () use ($sql): bool {
            return $this->pdo->exec($sql) !== false;
        });
    }

    /**
     * SELECT com bindings; retorna lista de objetos.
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

    /** Indica se há uma transação aberta. */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * prepare() escolhe leitura ou escrita pelo SQL.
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

    /** Repassa ao PDO de escrita os métodos não definidos no proxy. */
    public function __call(string $method, array $args): mixed
    {
        return $this->pdo->{$method}(...$args);
    }

    // ─── Transação: ganchos do manages_transactions ─────────────────────────

    /**
     * Lock timeout na transação de fora.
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
                // ms — default do SQL Server é -1 (infinito)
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
            // Conexão pode já ter caído após timeout — ignore.
        }
    }

    protected function normalize_transaction_exception(\Throwable $e): \Throwable
    {
        // Sem lock timeout ligado (ex.: conexão dos testes), o erro sobe como veio.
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

    // ─── Internos ───────────────────────────────────────────────────────────

    /**
     * Se o SQL Server recusar o índice porque a tabela nasceu com ANSI_NULLS
     * desligado, recria a tabela na sessão atual (que está com a opção ligada)
     * e tenta o comando de novo. Uma vez só.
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
