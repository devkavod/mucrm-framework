<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\support\log;
use PDO;
use PDOException;

/**
 * Conexão única com o banco de dados, configurada em system.database.
 *
 * Drivers: mysql (padrão), sqlsrv, dblib e pgsql. get_instance() devolve o proxy
 * usado pelo ORM e pela facade DB: oferece table(), select(), statement(),
 * transaction() e repassa ao PDO os demais métodos.
 *
 *   DB::transaction(function () {
 *       DB::table('accounts')->where('id', 1)->update(['zen' => 0]);
 *   });
 *
 * As transações aplicam um lock timeout (system.database.lock_timeout_ms, padrão
 * DEFAULT_LOCK_TIMEOUT_MS) para não esperar indefinidamente por um registro bloqueado.
 *
 * No sqlsrv, a sessão nasce com as opções SET que o SQL Server exige para índices.
 * schema e migrations usam este mesmo PDO, então a tabela e o índice nascem na sessão
 * já configurada.
 */
final class connection
{
    /** Proxy PDO */
    private static ?object $instance = null;

    /** PDO bruto (FETCH_ASSOC) para queries diretas */
    private static ?PDO $pdo = null;

    /**
     * Tempo máximo (ms) esperando lock dentro de DB::transaction().
     * SQL Server default é -1 (espera infinita) — isso vira “request eterno”.
     */
    public const DEFAULT_LOCK_TIMEOUT_MS = 8000;

    /** Timeout de query PDO sqlsrv (segundos). */
    public const DEFAULT_QUERY_TIMEOUT_SECONDS = 30;

    /**
     * Opções de sessão do SQL Server para criar índices, inclusive os filtrados
     * (unique em coluna nullable, como queue_jobs.signature).
     *
     * A tabela guarda o ANSI_NULLS da sessão em que foi criada. O índice seguinte
     * só é aceito se a tabela e o CREATE INDEX estiverem com estas opções — por
     * isso elas entram na conexão, antes de qualquer migration, e não no arquivo
     * de migration.
     *
     * @var list<string>
     */
    private const SQLSRV_SESSION_OPTIONS = [
        'SET ANSI_NULLS ON',
        'SET QUOTED_IDENTIFIER ON',
        'SET ANSI_PADDING ON',
        'SET ANSI_WARNINGS ON',
        'SET ARITHABORT ON',
        'SET CONCAT_NULL_YIELDS_NULL ON',
        'SET NUMERIC_ROUNDABORT OFF',
    ];

    /**
     * Proxy da conexão, criado na primeira chamada e reaproveitado depois.
     *
     * @throws \RuntimeException Se não for possível conectar (detalhes vão para o log).
     */
    public static function get_instance(): object
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        try {
            $driver   = (string) config('system.database.default');
            $host     = (string) config("system.database.{$driver}.connection.host");
            $port     = (string) config("system.database.{$driver}.connection.port");
            $dbname   = (string) config("system.database.{$driver}.connection.database");
            $username = (string) config("system.database.{$driver}.connection.username");
            $password = (string) config("system.database.{$driver}.connection.password");

            $queryTimeout = max(1, (int) (config('system.database.query_timeout_seconds') ?? self::DEFAULT_QUERY_TIMEOUT_SECONDS));

            $dsn = match ($driver) {
                'dblib'  => "dblib:host={$host}:{$port};dbname={$dbname}",
                // Não meter LoginTimeout/Trust* no DSN: em alguns hosts derruba o site inteiro.
                'sqlsrv' => "sqlsrv:Server={$host},{$port};Database={$dbname}",
                'pgsql'  => "pgsql:host={$host};port={$port};dbname={$dbname}",
                default  => "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4",
            };

            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
                PDO::ATTR_CASE               => PDO::CASE_NATURAL,
            ];

            if ($driver === 'dblib') {
                $options[PDO::ATTR_EMULATE_PREPARES] = true;
            } elseif ($driver === 'sqlsrv') {
                $options[PDO::SQLSRV_ATTR_ENCODING] = PDO::SQLSRV_ENCODING_UTF8;
            } elseif ($driver === 'pgsql') {
                $options[PDO::ATTR_STRINGIFY_FETCHES] = false;
                $options[PDO::ATTR_EMULATE_PREPARES]  = true;
                $options[PDO::ATTR_TIMEOUT]           = $queryTimeout;
                $options[PDO::ATTR_PERSISTENT]        = false;
                $options[PDO::ATTR_AUTOCOMMIT]        = true;
            } else {
                $options[PDO::ATTR_STRINGIFY_FETCHES] = false;
                $options[PDO::ATTR_TIMEOUT]           = $queryTimeout;
            }

            $pdo = new PDO($dsn, $username, $password, $options);

            // Timeout de query depois do connect (se o driver não suportar, ignora).
            if ($driver === 'sqlsrv' && defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
                try {
                    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $queryTimeout);
                } catch (\Throwable) {
                    // Host sem suporte — não derruba o site.
                }
            }

            // Mesma sessão que schema::build() e o migrator usam em seguida.
            self::configure_session($pdo, $driver);

            self::$pdo = $pdo;

            // Proxy da conexão: métodos próprios + repasse ao PDO via __call().
            self::$instance = new class ($pdo) {
                public function __construct(private readonly PDO $pdo)
                {
                }

                /** PDO da conexão. */
                public function getPdo(): PDO
                {
                    return $this->pdo;
                }

                /** Gramática SQL do driver configurado. */
                public function grammar(): object
                {
                    $driver = (string) config('system.database.default');

                    return match ($driver) {
                        'mysql' => new \MUCRM\engine\eloquent\query\mysql_grammar(
                            \MUCRM\engine\eloquent\query\mysql_grammar::supports_skip_locked(
                                (string) $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION)
                            )
                        ),
                        'pgsql' => new \MUCRM\engine\eloquent\query\postgre_grammar(),
                        'sqlsrv', 'dblib' => new \MUCRM\engine\eloquent\query\sql_server_grammar(),
                        default => throw new \RuntimeException("grammar não suportado para driver {$driver}"),
                    };
                }

                /** Query builder para a tabela; os resultados são objetos stdClass. */
                public function table(string $table): builder
                {
                    return new builder($this->pdo, $table, \stdClass::class);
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
                    $statement = $this->pdo->prepare($sql);

                    return $statement->execute(array_values($bindings));
                }

                /**
                 * Executa SQL sem prepare (DDL multi-statement quando o driver exige).
                 */
                public function unprepared(string $sql): bool
                {
                    return $this->pdo->exec($sql) !== false;
                }

                /**
                 * SELECT com bindings; retorna lista de objetos.
                 *
                 * @return list<object>
                 */
                public function select(string $sql, array $bindings = []): array
                {
                    $statement = $this->pdo->prepare($sql);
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
                 * Executa o callback em uma transação, com lock timeout. Em caso de exceção,
                 * faz rollback, registra no log e relança a exceção.
                 *
                 * SQL Server: SET LOCK_TIMEOUT {ms}
                 * MySQL:      innodb_lock_wait_timeout {s}
                 */
                public function transaction(callable $callback): mixed
                {
                    $driver        = (string) config('system.database.default');
                    $lockTimeoutMs = (int) (config('system.database.lock_timeout_ms') ?? connection::DEFAULT_LOCK_TIMEOUT_MS);
                    $lockTimeoutMs = max(0, $lockTimeoutMs);
                    $applied       = false;

                    try {
                        $applied = $this->apply_lock_timeout($driver, $lockTimeoutMs);

                        $this->pdo->beginTransaction();

                        try {
                            $result = $callback();
                            $this->pdo->commit();

                            return $result;
                        } catch (\Throwable $e) {
                            if ($this->pdo->inTransaction()) {
                                $this->pdo->rollBack();
                            }

                            $e = $this->normalize_lock_timeout_exception($e, $lockTimeoutMs);

                            log::error('Transaction falhou e foi revertida', [
                                'message' => $e->getMessage(),
                                'file'    => $e->getFile(),
                                'line'    => $e->getLine(),
                            ]);

                            throw $e;
                        }
                    } finally {
                        if ($applied) {
                            $this->restore_lock_timeout($driver);
                        }
                    }
                }

                private function apply_lock_timeout(string $driver, int $lockTimeoutMs): bool
                {
                    if ($lockTimeoutMs <= 0) {
                        return false;
                    }

                    try {
                        if (in_array($driver, ['sqlsrv', 'dblib'], true)) {
                            // ms — default do SQL Server é -1 (infinito)
                            $this->pdo->exec('SET LOCK_TIMEOUT ' . $lockTimeoutMs);

                            return true;
                        }

                        if ($driver === 'mysql') {
                            $seconds = max(1, (int) ceil($lockTimeoutMs / 1000));
                            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $seconds);

                            return true;
                        }
                    } catch (\Throwable $e) {
                        log::warning('Não foi possível aplicar lock timeout', [
                            'driver'  => $driver,
                            'message' => $e->getMessage(),
                        ]);
                    }

                    return false;
                }

                private function restore_lock_timeout(string $driver): void
                {
                    try {
                        if (in_array($driver, ['sqlsrv', 'dblib'], true)) {
                            $this->pdo->exec('SET LOCK_TIMEOUT -1');
                        } elseif ($driver === 'mysql') {
                            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 50');
                        }
                    } catch (\Throwable) {
                        // Conexão pode já ter caído após timeout — ignore.
                    }
                }

                private function normalize_lock_timeout_exception(\Throwable $e, int $lockTimeoutMs): \Throwable
                {
                    if (!$this->is_lock_timeout($e)) {
                        return $e;
                    }

                    return new \RuntimeException(
                        "Lock timeout: outra operação está usando este registro e a espera passou de {$lockTimeoutMs}ms. "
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

                /** Repassa ao PDO os métodos não definidos no proxy. */
                public function __call(string $method, array $args): mixed
                {
                    return $this->pdo->{$method}(...$args);
                }
            };
        } catch (PDOException $exception) {
            log::error('Falha na conexão com o banco de dados', [
                'message' => $exception->getMessage(),
                'driver'  => $driver ?? 'unknown',
                'host'    => $host ?? 'unknown',
                'dbname'  => $dbname ?? 'unknown',
            ]);

            throw new \RuntimeException('Erro ao conectar ao banco de dados', 500, $exception);
        }

        return self::$instance;
    }

    /**
     * Aplica as opções de sessão do driver nesta conexão PDO.
     *
     * Só o sqlsrv recebe comandos do SQL Server. MySQL, PostgreSQL, dblib e os
     * demais seguem sem alteração. Cada PDO novo passa por aqui, então uma
     * reconexão (get_instance() com a instância anterior descartada) aplica de novo.
     */
    private static function configure_session(PDO $pdo, string $driver): void
    {
        if ($driver !== 'sqlsrv') {
            return;
        }

        foreach (self::SQLSRV_SESSION_OPTIONS as $statement) {
            $pdo->exec($statement);
        }
    }

    /**
     * PDO bruto (modo associativo) para queries diretas.
     */
    public static function pdo(): PDO
    {
        self::get_instance();

        if (self::$pdo === null) {
            throw new \RuntimeException('PDO não inicializado.');
        }

        self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return self::$pdo;
    }
}
