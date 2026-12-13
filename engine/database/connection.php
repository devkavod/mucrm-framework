<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\support\log;
use PDO;
use PDOException;

/**
 * Conexão com o banco, configurada em system.database.
 *
 * Drivers: mysql (padrão), sqlsrv, dblib e pgsql. get_instance() devolve o proxy
 * usado pelo ORM e pela facade DB: table(), select(), statement(), transaction().
 *
 * Sem réplica, leitura e escrita usam o mesmo PDO. Com system.database.{driver}.read,
 * SELECT fora de transação vai para a réplica; escrita e tudo dentro de
 * DB::transaction() vão para o primário.
 *
 *   DB::transaction(function () {
 *       DB::table('accounts')->where('id', 1)->update(['balance' => 0]);
 *   });
 *
 * No sqlsrv, a sessão nasce com as opções SET exigidas para índices.
 */
final class connection
{
    /** Proxy PDO */
    private static ?object $instance = null;

    /** PDO de escrita (primário). Também usado por pdo(). */
    private static ?PDO $pdo = null;

    /** @var list<PDO> PDOs de leitura; sem réplica, aponta para o de escrita. */
    private static array $read_pdos = [];

    /**
     * Tempo máximo (ms) esperando lock dentro de DB::transaction().
     * SQL Server default é -1 (espera infinita) — isso vira “request eterno”.
     */
    public const DEFAULT_LOCK_TIMEOUT_MS = 8000;

    /** Timeout de query PDO sqlsrv (segundos). */
    public const DEFAULT_QUERY_TIMEOUT_SECONDS = 30;

    /** @var list<callable(): void> Callbacks após commit bem-sucedido. */
    private static array $after_commit = [];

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
            $driver = (string) config('system.database.default');
            $write  = self::write_config($driver);
            $host   = $write['host'];
            $dbname = $write['database'];

            $pdo = self::make_pdo($driver, $write);
            self::configure_session($pdo, $driver);
            self::$pdo = $pdo;

            $reads = [];
            foreach (self::read_configs($driver, $write) as $read) {
                $read_pdo = self::make_pdo($driver, $read);
                self::configure_session($read_pdo, $driver);
                $reads[] = $read_pdo;
            }
            self::$read_pdos = $reads === [] ? [$pdo] : $reads;

            $repair = static function (PDO $pdo, PDOException $exception): bool {
                return self::repaired_ansi_nulls_table($pdo, $exception);
            };

            self::$instance = new class ($pdo, self::$read_pdos, $repair) {
                /** @param list<PDO> $reads */
                public function __construct(
                    private readonly PDO $pdo,
                    private array $reads,
                    private \Closure $repair
                ) {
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
                 * Se o SQL Server recusar o índice porque a tabela nasceu com ANSI_NULLS
                 * desligado, recria a tabela na sessão atual (que está com a opção ligada)
                 * e tenta o comando de novo. Uma vez só.
                 */
                private function attempt(callable $run): mixed
                {
                    try {
                        return $run();
                    } catch (PDOException $exception) {
                        if (!($this->repair)($this->pdo, $exception)) {
                            throw $exception;
                        }

                        return $run();
                    }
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
                            connection::run_after_commit();

                            return $result;
                        } catch (\Throwable $e) {
                            if ($this->pdo->inTransaction()) {
                                $this->pdo->rollBack();
                            }

                            connection::clear_after_commit();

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

                /**
                 * prepare() escolhe leitura ou escrita pelo SQL.
                 * Demais métodos do PDO vão para o primário.
                 */
                public function prepare(string $query, array $options = []): \PDOStatement|traced_statement|false
                {
                    $stmt = $this->pdo_for_sql($query)->prepare($query, $options);

                    return connection::trace_statement($stmt, $query);
                }

                public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
                {
                    return \MUCRM\engine\telemetry\tracer::measure(
                        'db.query',
                        function () use ($query, $fetchMode, $fetchModeArgs) {
                            $pdo = $this->pdo_for_sql($query);

                            if ($fetchMode === null) {
                                return $pdo->query($query);
                            }

                            return $pdo->query($query, $fetchMode, ...$fetchModeArgs);
                        },
                        [
                            'db.system'    => 'sql',
                            'db.statement' => connection::span_sql($query),
                        ]
                    );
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

                public function beginTransaction(): bool
                {
                    return $this->pdo->beginTransaction();
                }

                public function commit(): bool
                {
                    $ok = $this->pdo->commit();

                    if ($ok) {
                        connection::run_after_commit();
                    }

                    return $ok;
                }

                public function rollBack(): bool
                {
                    $ok = $this->pdo->rollBack();
                    connection::clear_after_commit();

                    return $ok;
                }

                /** Repassa ao PDO de escrita os métodos não definidos no proxy. */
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
     * Configuração do primário (escrita).
     *
     * @return array{host: string, port: string, database: string, username: string, password: string}
     */
    private static function write_config(string $driver): array
    {
        return [
            'host'     => (string) config("system.database.{$driver}.connection.host"),
            'port'     => (string) config("system.database.{$driver}.connection.port"),
            'database' => (string) config("system.database.{$driver}.connection.database"),
            'username' => (string) config("system.database.{$driver}.connection.username"),
            'password' => (string) config("system.database.{$driver}.connection.password"),
        ];
    }

    /**
     * Lista de overrides de leitura. Vazio = usa o primário.
     *
     * Formatos:
     *   'read' => [['host' => 'replica-1'], ['host' => 'replica-2']]
     *   'read' => ['host' => ['replica-1', 'replica-2']]
     *   'read' => ['host' => 'replica-1']
     *
     * @param array{host: string, port: string, database: string, username: string, password: string} $write
     * @return list<array{host: string, port: string, database: string, username: string, password: string}>
     */
    private static function read_configs(string $driver, array $write): array
    {
        $read = config("system.database.{$driver}.read");

        if (!is_array($read) || $read === []) {
            return [];
        }

        if (array_is_list($read)) {
            $out = [];
            foreach ($read as $item) {
                if (is_string($item)) {
                    $out[] = array_merge($write, ['host' => $item]);
                } elseif (is_array($item)) {
                    $out[] = array_merge($write, array_intersect_key($item, $write));
                }
            }

            return $out;
        }

        if (isset($read['host'])) {
            $hosts = is_array($read['host']) ? $read['host'] : [$read['host']];
            $base  = array_merge($write, array_intersect_key($read, $write));
            $out   = [];

            foreach ($hosts as $host) {
                $out[] = array_merge($base, ['host' => (string) $host]);
            }

            return $out;
        }

        return [array_merge($write, array_intersect_key($read, $write))];
    }

    /**
     * @param array{host: string, port: string, database: string, username: string, password: string} $cfg
     */
    private static function make_pdo(string $driver, array $cfg): PDO
    {
        $host     = $cfg['host'];
        $port     = $cfg['port'];
        $dbname   = $cfg['database'];
        $username = $cfg['username'];
        $password = $cfg['password'];

        $queryTimeout = max(1, (int) (config('system.database.query_timeout_seconds') ?? self::DEFAULT_QUERY_TIMEOUT_SECONDS));

        $dsn = match ($driver) {
            'dblib'  => self::dblib_dsn($host, $port, $dbname),
            'sqlsrv' => "sqlsrv:Server={$host},{$port};Database={$dbname}",
            'pgsql'  => "pgsql:host={$host};port={$port};dbname={$dbname}",
            default  => "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4",
        };

        $pdo = new PDO($dsn, $username, $password, self::pdo_options($driver, $queryTimeout));

        if ($driver === 'sqlsrv' && defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            try {
                $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $queryTimeout);
            } catch (\Throwable) {
            }
        }

        return $pdo;
    }

    /**
     * Opções do PDO de cada driver: erros como exceção, fetch em objeto, timeout e o
     * que cada driver precisa a mais.
     *
     * @return array<int, mixed>
     */
    public static function pdo_options(string $driver, int $queryTimeout): array
    {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_CASE               => PDO::CASE_NATURAL,
        ];

        if ($driver === 'dblib') {
            $options[PDO::ATTR_EMULATE_PREPARES] = true;

            // No PDO_DBLIB, ATTR_TIMEOUT vale para o login e para cada consulta.
            $options[PDO::ATTR_TIMEOUT] = $queryTimeout;

            // UNIQUEIDENTIFIER: sem isto o PDO_DBLIB devolve os 16 bytes crus, na ordem
            // interna do SQL Server (os três primeiros grupos invertidos). Esses bytes não
            // voltam como parâmetro (o PDO_DBLIB monta o valor como texto entre aspas) e
            // um bin2hex() deles dá outro UUID. Com a opção, vem o texto de 36 caracteres
            // em maiúsculas, igual ao pdo_sqlsrv, e o mesmo valor serve no WHERE/UPDATE.
            $stringifyUuid = self::dblib_stringify_uuid_attribute();

            if ($stringifyUuid !== null) {
                $options[$stringifyUuid] = true;
            }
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

        return $options;
    }

    /**
     * DSN do PDO_DBLIB (FreeTDS).
     *
     * Opções lidas de system.database.dblib.connection:
     *   - charset: padrão 'UTF-8', como o pdo_sqlsrv. Sem ele o FreeTDS usa o
     *     "client charset" do freetds.conf (muitas vezes ISO-8859-1) e acentos chegam
     *     quebrados. Use '' para deixar o freetds.conf decidir.
     *   - version: versão do protocolo TDS (7.4 para SQL Server 2012+, 7.3 para 2008,
     *     7.2 para 2005). Vazio = o que estiver no freetds.conf.
     *
     * @throws \InvalidArgumentException Se charset ou version tiverem caracteres inválidos.
     */
    public static function dblib_dsn(string $host, string $port, string $dbname): string
    {
        $dsn = "dblib:host={$host}:{$port};dbname={$dbname}";

        $charset = config('system.database.dblib.connection.charset');
        $charset = $charset === null ? 'UTF-8' : trim((string) $charset);

        $version = trim((string) (config('system.database.dblib.connection.version') ?? ''));

        foreach (['charset' => $charset, 'version' => $version] as $option => $value) {
            if ($value === '') {
                continue;
            }

            // Estes valores entram no DSN: nada de ';' ou '=' que abra outra opção.
            if (preg_match('/^[A-Za-z0-9_.\-]+$/', $value) !== 1) {
                throw new \InvalidArgumentException("Valor inválido em system.database.dblib.connection.{$option}: {$value}");
            }

            $dsn .= ";{$option}={$value}";
        }

        return $dsn;
    }

    /**
     * Atributo do PDO_DBLIB que devolve UNIQUEIDENTIFIER como texto, ou null quando a
     * extensão não o oferece. O PHP 8.4 o expõe em Pdo\Dblib; antes, só em PDO.
     */
    public static function dblib_stringify_uuid_attribute(): ?int
    {
        if (defined('Pdo\Dblib::ATTR_STRINGIFY_UNIQUEIDENTIFIER')) {
            return (int) constant('Pdo\Dblib::ATTR_STRINGIFY_UNIQUEIDENTIFIER');
        }

        if (defined('PDO::DBLIB_ATTR_STRINGIFY_UNIQUEIDENTIFIER')) {
            return (int) constant('PDO::DBLIB_ATTR_STRINGIFY_UNIQUEIDENTIFIER');
        }

        return null;
    }

    /**
     * SELECT / SHOW / DESCRIBE / EXPLAIN / WITH (sem escrita) → leitura.
     */
    public static function is_read_sql(string $sql): bool
    {
        $sql = ltrim($sql);

        if (preg_match('/^(INSERT|UPDATE|DELETE|REPLACE|MERGE|CREATE|ALTER|DROP|TRUNCATE|GRANT|REVOKE|CALL|EXEC|EXECUTE|SET|DECLARE|BEGIN|COMMIT|ROLLBACK)\b/i', $sql) === 1) {
            return false;
        }

        if (preg_match('/^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql) === 1) {
            return true;
        }

        if (preg_match('/^WITH\b/i', $sql) === 1) {
            return preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) !== 1;
        }

        return false;
    }

    /**
     * Envolve o statement com span de execute quando o tracer está ligado.
     *
     * @return \PDOStatement|traced_statement|false
     */
    public static function trace_statement(\PDOStatement|false $statement, string $sql): \PDOStatement|traced_statement|false
    {
        if ($statement === false || !\MUCRM\engine\telemetry\tracer::enabled()) {
            return $statement;
        }

        return new traced_statement($statement, $sql);
    }

    public static function span_sql(string $sql): string
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;

        if (strlen($sql) > 200) {
            return substr($sql, 0, 197) . '...';
        }

        return $sql;
    }

    /**
     * Injeta PDOs nos testes (SQLite em memória, etc.).
     *
     * @param list<PDO> $reads
     */
    public static function swap_for_test(PDO $write, array $reads = []): object
    {
        self::$pdo       = $write;
        self::$read_pdos = $reads === [] ? [$write] : array_values($reads);

        $repair = static function (PDO $pdo, PDOException $exception): bool {
            return self::repaired_ansi_nulls_table($pdo, $exception);
        };

        self::$instance = new class ($write, self::$read_pdos, $repair) {
            /** @param list<PDO> $reads */
            public function __construct(
                private readonly PDO $pdo,
                private array $reads,
                private \Closure $repair
            ) {
            }

            public function getPdo(): PDO
            {
                return $this->pdo;
            }

            public function getReadPdo(): PDO
            {
                return $this->reads === [] ? $this->pdo : $this->reads[array_rand($this->reads)];
            }

            public function prepare(string $query, array $options = []): \PDOStatement|traced_statement|false
            {
                $pdo = $this->pdo->inTransaction() || !connection::is_read_sql($query)
                    ? $this->pdo
                    : $this->getReadPdo();

                return connection::trace_statement($pdo->prepare($query, $options), $query);
            }

            public function select(string $sql, array $bindings = []): array
            {
                $statement = $this->prepare($sql);
                $statement->execute(array_values($bindings));
                $rows = $statement->fetchAll(PDO::FETCH_OBJ);

                return is_array($rows) ? $rows : [];
            }

            public function table(string $table): builder
            {
                return new builder($this, $table, \stdClass::class);
            }

            public function inTransaction(): bool
            {
                return $this->pdo->inTransaction();
            }

            public function beginTransaction(): bool
            {
                return $this->pdo->beginTransaction();
            }

            public function commit(): bool
            {
                $ok = $this->pdo->commit();

                if ($ok) {
                    connection::run_after_commit();
                }

                return $ok;
            }

            public function rollBack(): bool
            {
                $ok = $this->pdo->rollBack();
                connection::clear_after_commit();

                return $ok;
            }

            public function exec(string $statement): int|false
            {
                return $this->pdo->exec($statement);
            }

            public function __call(string $method, array $args): mixed
            {
                return $this->pdo->{$method}(...$args);
            }
        };

        return self::$instance;
    }

    /** Limpa a conexão em cache (testes). */
    public static function flush(): void
    {
        self::$instance  = null;
        self::$pdo       = null;
        self::$read_pdos = [];
        self::$after_commit = [];
    }

    /**
     * Agenda um callback para depois do commit. Sem transação aberta, roda na hora.
     * Em rollback, a fila é descartada.
     *
     * @param callable(): void $callback
     */
    public static function after_commit(callable $callback): void
    {
        $instance = self::$instance;

        if ($instance === null || !method_exists($instance, 'inTransaction') || !$instance->inTransaction()) {
            $callback();

            return;
        }

        self::$after_commit[] = $callback;
    }

    /** @internal */
    public static function run_after_commit(): void
    {
        $callbacks = self::$after_commit;
        self::$after_commit = [];

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    /** @internal */
    public static function clear_after_commit(): void
    {
        self::$after_commit = [];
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
     * A tabela guarda o ANSI_NULLS da sessão em que foi criada. SET posterior não muda
     * isso, e um índice filtrado exige a opção ligada. Recria a tabela nesta sessão
     * (já configurada) preservando colunas, chave, índices, chaves estrangeiras e linhas.
     */
    private static function repaired_ansi_nulls_table(PDO $pdo, PDOException $exception): bool
    {
        $message = $exception->getMessage();

        if (!str_contains($message, 'SET options off') || !str_contains($message, 'ANSI_NULLS')) {
            return false;
        }

        if (preg_match("/Object '([A-Za-z0-9_]+)'/", $message, $match) !== 1) {
            return false;
        }

        self::configure_session($pdo, 'sqlsrv');
        self::rebuild_table_with_session_options($pdo, $match[1]);

        return true;
    }

    private static function rebuild_table_with_session_options(PDO $pdo, string $table): void
    {
        $shadow = substr($table, 0, 120) . '__ansi';
        $objectId = "OBJECT_ID('" . $table . "')";

        $triggers = (int) $pdo->query("SELECT COUNT(*) FROM sys.triggers WHERE parent_id = {$objectId}")->fetchColumn();
        if ($triggers > 0) {
            throw new \RuntimeException("A tabela {$table} tem trigger. Recrie-a manualmente com ANSI_NULLS ON antes do índice.");
        }

        $columns = self::sqlsrv_rows($pdo, "
            SELECT c.name AS name, ty.name AS type_name, c.max_length AS max_length,
                   c.precision AS precision, c.scale AS scale, c.is_nullable AS is_nullable,
                   c.is_identity AS is_identity, c.collation_name AS collation_name,
                   CAST(ic.seed_value AS varchar(20)) AS seed_value,
                   CAST(ic.increment_value AS varchar(20)) AS increment_value,
                   dc.definition AS default_definition, cc.definition AS computed_definition,
                   cc.is_persisted AS is_persisted
            FROM sys.columns c
            JOIN sys.types ty ON c.user_type_id = ty.user_type_id
            LEFT JOIN sys.identity_columns ic ON ic.object_id = c.object_id AND ic.column_id = c.column_id
            LEFT JOIN sys.default_constraints dc ON dc.parent_object_id = c.object_id AND dc.parent_column_id = c.column_id
            LEFT JOIN sys.computed_columns cc ON cc.object_id = c.object_id AND cc.column_id = c.column_id
            WHERE c.object_id = {$objectId}
            ORDER BY c.column_id
        ");

        if ($columns === []) {
            throw new \RuntimeException("Tabela {$table} não encontrada para recriar com ANSI_NULLS ON.");
        }

        $indexes = self::sqlsrv_index_groups($pdo, $objectId);
        $foreignKeys = self::sqlsrv_foreign_keys($pdo, $objectId);

        $definitions = [];
        $insertColumns = [];
        $identity = false;

        foreach ($columns as $column) {
            $name = self::sqlsrv_quote($column['name']);
            $definitions[] = $name . ' ' . self::sqlsrv_column_ddl($column);
            if ($column['computed_definition'] === null || $column['computed_definition'] === '') {
                $insertColumns[] = $name;
                $identity = $identity || (int) $column['is_identity'] === 1;
            }
        }

        $primaryName = null;
        foreach ($indexes as $index) {
            if (!$index['primary']) {
                continue;
            }
            // O nome da PK é único no banco. A cópia nasce sem nome e recupera o original
            // depois que a tabela antiga sai.
            $primaryName = $index['name'];
            $definitions[] = 'PRIMARY KEY (' . implode(', ', $index['keys']) . ')';
        }

        $quoted = self::sqlsrv_quote($table);
        $quotedShadow = self::sqlsrv_quote($shadow);
        $columnList = implode(', ', $insertColumns);
        $ownTransaction = !$pdo->inTransaction();

        if ($ownTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $pdo->exec('IF OBJECT_ID(\'' . $shadow . '\', \'U\') IS NOT NULL DROP TABLE ' . $quotedShadow);
            $pdo->exec('CREATE TABLE ' . $quotedShadow . ' (' . implode(', ', $definitions) . ')');

            if ($identity) {
                $pdo->exec('SET IDENTITY_INSERT ' . $quotedShadow . ' ON');
            }
            $pdo->exec('INSERT INTO ' . $quotedShadow . ' (' . $columnList . ') SELECT ' . $columnList . ' FROM ' . $quoted);
            if ($identity) {
                $pdo->exec('SET IDENTITY_INSERT ' . $quotedShadow . ' OFF');
            }

            foreach ($foreignKeys as $foreignKey) {
                $pdo->exec('ALTER TABLE ' . self::sqlsrv_quote($foreignKey['parent']) . ' DROP CONSTRAINT ' . self::sqlsrv_quote($foreignKey['name']));
            }

            $pdo->exec('DROP TABLE ' . $quoted);
            $pdo->exec("EXEC sp_rename '" . $shadow . "', '" . $table . "'");

            if ($primaryName !== null) {
                $currentPrimary = $pdo->query(
                    "SELECT name FROM sys.indexes WHERE object_id = OBJECT_ID('" . $table . "') AND is_primary_key = 1"
                )->fetchColumn();
                if (is_string($currentPrimary) && $currentPrimary !== '' && $currentPrimary !== $primaryName) {
                    $pdo->exec("EXEC sp_rename N'" . $table . '.' . $currentPrimary . "', N'" . $primaryName . "', N'INDEX'");
                }
            }

            foreach ($indexes as $index) {
                if ($index['primary']) {
                    continue;
                }
                $unique = $index['unique'] ? 'UNIQUE ' : '';
                $filter = $index['filter'] !== '' ? ' WHERE ' . $index['filter'] : '';
                $include = $index['included'] === [] ? '' : ' INCLUDE (' . implode(', ', $index['included']) . ')';
                $pdo->exec(
                    'CREATE ' . $unique . 'INDEX ' . self::sqlsrv_quote($index['name'])
                    . ' ON ' . $quoted . ' (' . implode(', ', $index['keys']) . ')' . $include . $filter
                );
            }

            foreach ($foreignKeys as $foreignKey) {
                $pdo->exec(
                    'ALTER TABLE ' . self::sqlsrv_quote($foreignKey['parent'])
                    . ' ADD CONSTRAINT ' . self::sqlsrv_quote($foreignKey['name'])
                    . ' FOREIGN KEY (' . implode(', ', $foreignKey['parent_columns']) . ')'
                    . ' REFERENCES ' . self::sqlsrv_quote($foreignKey['referenced'])
                    . ' (' . implode(', ', $foreignKey['referenced_columns']) . ')'
                    . $foreignKey['actions']
                );
            }

            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $exception) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function sqlsrv_rows(PDO $pdo, string $sql): array
    {
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            return array_change_key_case($row, CASE_LOWER);
        }, is_array($rows) ? $rows : []);
    }

    /**
     * @return list<array{name: string, primary: bool, unique: bool, filter: string, keys: list<string>, included: list<string>}>
     */
    private static function sqlsrv_index_groups(PDO $pdo, string $objectId): array
    {
        $rows = self::sqlsrv_rows($pdo, "
            SELECT i.name AS index_name, i.is_primary_key AS is_primary_key, i.is_unique AS is_unique,
                   i.filter_definition AS filter_definition, c.name AS column_name,
                   ic.is_included_column AS is_included_column, ic.is_descending_key AS is_descending_key,
                   ic.key_ordinal AS key_ordinal
            FROM sys.indexes i
            JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
            JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
            WHERE i.object_id = {$objectId} AND i.type > 0 AND i.name IS NOT NULL
            ORDER BY i.index_id, ic.key_ordinal, ic.index_column_id
        ");

        $groups = [];
        foreach ($rows as $row) {
            $name = (string) $row['index_name'];
            if (!isset($groups[$name])) {
                $groups[$name] = [
                    'name' => $name,
                    'primary' => (int) $row['is_primary_key'] === 1,
                    'unique' => (int) $row['is_unique'] === 1,
                    'filter' => (string) ($row['filter_definition'] ?? ''),
                    'keys' => [],
                    'included' => [],
                ];
            }
            $column = self::sqlsrv_quote((string) $row['column_name']);
            if ((int) $row['is_included_column'] === 1) {
                $groups[$name]['included'][] = $column;
                continue;
            }
            if ((int) $row['is_descending_key'] === 1) {
                $column .= ' DESC';
            }
            $groups[$name]['keys'][] = $column;
        }

        return array_values($groups);
    }

    /**
     * @return list<array{name: string, parent: string, referenced: string, parent_columns: list<string>, referenced_columns: list<string>, actions: string}>
     */
    private static function sqlsrv_foreign_keys(PDO $pdo, string $objectId): array
    {
        $rows = self::sqlsrv_rows($pdo, "
            SELECT fk.name AS fk_name,
                   OBJECT_NAME(fk.parent_object_id) AS parent_table,
                   OBJECT_NAME(fk.referenced_object_id) AS referenced_table,
                   COL_NAME(fkc.parent_object_id, fkc.parent_column_id) AS parent_column,
                   COL_NAME(fkc.referenced_object_id, fkc.referenced_column_id) AS referenced_column,
                   fk.delete_referential_action_desc AS on_delete,
                   fk.update_referential_action_desc AS on_update
            FROM sys.foreign_keys fk
            JOIN sys.foreign_key_columns fkc ON fkc.constraint_object_id = fk.object_id
            WHERE fk.parent_object_id = {$objectId} OR fk.referenced_object_id = {$objectId}
            ORDER BY fk.name, fkc.constraint_column_id
        ");

        $groups = [];
        foreach ($rows as $row) {
            $name = (string) $row['fk_name'];
            if (!isset($groups[$name])) {
                $delete = (string) $row['on_delete'];
                $update = (string) $row['on_update'];
                $actions = '';
                if ($delete !== '' && $delete !== 'NO_ACTION') {
                    $actions .= ' ON DELETE ' . str_replace('_', ' ', $delete);
                }
                if ($update !== '' && $update !== 'NO_ACTION') {
                    $actions .= ' ON UPDATE ' . str_replace('_', ' ', $update);
                }
                $groups[$name] = [
                    'name' => $name,
                    'parent' => (string) $row['parent_table'],
                    'referenced' => (string) $row['referenced_table'],
                    'parent_columns' => [],
                    'referenced_columns' => [],
                    'actions' => $actions,
                ];
            }
            $groups[$name]['parent_columns'][] = self::sqlsrv_quote((string) $row['parent_column']);
            $groups[$name]['referenced_columns'][] = self::sqlsrv_quote((string) $row['referenced_column']);
        }

        return array_values($groups);
    }

    /** @param array<string, mixed> $column */
    private static function sqlsrv_column_ddl(array $column): string
    {
        $computed = (string) ($column['computed_definition'] ?? '');
        if ($computed !== '') {
            $sql = 'AS ' . $computed;
            if ((int) ($column['is_persisted'] ?? 0) === 1) {
                $sql .= ' PERSISTED';
            }

            return $sql;
        }

        $type = strtolower((string) $column['type_name']);
        $length = (int) $column['max_length'];
        $precision = (int) $column['precision'];
        $scale = (int) $column['scale'];
        $sql = match ($type) {
            'varchar', 'char', 'binary', 'varbinary' => $length < 0 ? $type . '(max)' : $type . '(' . $length . ')',
            'nvarchar', 'nchar' => $length < 0 ? $type . '(max)' : $type . '(' . (int) ($length / 2) . ')',
            'decimal', 'numeric' => $type . '(' . $precision . ',' . $scale . ')',
            'datetime2', 'datetimeoffset', 'time' => $type . '(' . $scale . ')',
            default => $type,
        };

        $collation = (string) ($column['collation_name'] ?? '');
        if ($collation !== '' && preg_match('/^[A-Za-z0-9_]+$/', $collation) === 1) {
            $sql .= ' COLLATE ' . $collation;
        }

        if ((int) $column['is_identity'] === 1) {
            $seed = (int) ($column['seed_value'] ?: 1);
            $increment = (int) ($column['increment_value'] ?: 1);
            $sql .= ' IDENTITY(' . $seed . ',' . $increment . ')';
        }

        $sql .= (int) $column['is_nullable'] === 1 ? ' NULL' : ' NOT NULL';

        $default = (string) ($column['default_definition'] ?? '');
        if ($default !== '') {
            $sql .= ' DEFAULT ' . $default;
        }

        return $sql;
    }

    private static function sqlsrv_quote(string $identifier): string
    {
        return '[' . str_replace(']', ']]', $identifier) . ']';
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
