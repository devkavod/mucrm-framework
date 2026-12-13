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
 * (connection_proxy) usado pelo ORM e pela facade DB: table(), select(), statement(),
 * transaction().
 *
 * Sem réplica, leitura e escrita usam o mesmo PDO. Com system.database.{driver}.read,
 * SELECT fora de transação vai para a réplica; escrita e tudo dentro de
 * DB::transaction() vão para o primário.
 *
 *   DB::transaction(function () {
 *       DB::table('accounts')->where('id', 1)->update(['balance' => 0]);
 *   });
 *
 * Conexões nomeadas, para falar com mais de um banco no mesmo request:
 *
 *   'database' => [
 *       'default' => 'mysql',
 *       'mysql'   => ['connection' => [...]],
 *       'connections' => [
 *           'erp' => ['driver' => 'sqlsrv', 'host' => '10.0.0.9', 'port' => '1433',
 *                     'database' => 'ERP', 'username' => 'site', 'password' => '...'],
 *       ],
 *   ],
 *
 *   DB::connection('erp')->table('TB_CLIENTES')->get();
 *   class erp_customer extends model { protected ?string $connection = 'erp'; }
 *
 * O nome de um bloco de driver também serve: com system.database.sqlsrv preenchido,
 * DB::connection('sqlsrv') abre essa conexão.
 *
 * No sqlsrv e no dblib, a sessão nasce com as opções SET exigidas para índices,
 * conferidas logo depois.
 */
final class connection
{
    /** @var array<string, connection_proxy> Conexões abertas, pelo nome ('default' é a padrão). */
    private static array $instances = [];

    /**
     * Tempo máximo (ms) esperando lock dentro de DB::transaction().
     * SQL Server default é -1 (espera infinita) — isso vira “request eterno”.
     */
    public const DEFAULT_LOCK_TIMEOUT_MS = 8000;

    /** Timeout de query PDO sqlsrv (segundos). */
    public const DEFAULT_QUERY_TIMEOUT_SECONDS = 30;

    /** @var array<string, list<array{0: int, 1: callable(): void}>> Callbacks após o commit de fora, por conexão e com o nível em que foram agendados. */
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
     * Drivers que falam com o SQL Server: pdo_sqlsrv (ODBC da Microsoft) e pdo_dblib
     * (FreeTDS). Os dois recebem as opções acima. Uma sessão do FreeTDS começa com
     * ANSI_NULLS, ANSI_PADDING, ANSI_WARNINGS, ARITHABORT e CONCAT_NULL_YIELDS_NULL
     * desligados, e sem elas o INSERT numa tabela com índice filtrado é recusado.
     *
     * @var list<string>
     */
    private const SQLSRV_DRIVERS = ['sqlsrv', 'dblib'];

    /**
     * Como cada opção precisa ficar na sessão (1 ligada, 0 desligada), e o bit dela
     * no @@OPTIONS, usado quando o servidor não informa a opção pelo SESSIONPROPERTY.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const SQLSRV_EXPECTED_OPTIONS = [
        'ANSI_NULLS'              => [1, 32],
        'QUOTED_IDENTIFIER'       => [1, 256],
        'ANSI_PADDING'            => [1, 16],
        'ANSI_WARNINGS'           => [1, 8],
        'ARITHABORT'              => [1, 64],
        'CONCAT_NULL_YIELDS_NULL' => [1, 4096],
        'NUMERIC_ROUNDABORT'      => [0, 8192],
    ];

    /**
     * Proxy da conexão, criado na primeira chamada e reaproveitado depois.
     *
     * @param string|null $name Nome da conexão; null ou 'default' = a padrão.
     * @throws \RuntimeException Se não for possível conectar (detalhes vão para o log).
     * @throws \InvalidArgumentException Se a conexão não estiver configurada.
     */
    public static function get_instance(?string $name = null): connection_proxy
    {
        $name = self::canonical_name($name);

        if (isset(self::$instances[$name])) {
            return self::$instances[$name];
        }

        $settings = self::settings($name);
        $driver   = $settings['driver'];
        $write    = $settings['write'];

        try {
            $pdo = self::make_pdo($driver, $write, $settings['query_timeout'], $settings['dblib'], $settings['sqlsrv']);
            self::configure_session($pdo, $driver);

            $reads = [];
            foreach ($settings['reads'] as $read) {
                $read_pdo = self::make_pdo($driver, $read, $settings['query_timeout'], $settings['dblib'], $settings['sqlsrv']);
                self::configure_session($read_pdo, $driver);
                $reads[] = $read_pdo;
            }

            $repair = static function (PDO $pdo, PDOException $exception): bool {
                return self::repaired_ansi_nulls_table($pdo, $exception);
            };

            return self::$instances[$name] = new connection_proxy(
                $pdo,
                $reads,
                $driver,
                $name,
                $repair,
                $settings['lock_timeout_ms']
            );
        } catch (PDOException $exception) {
            log::error('Falha na conexão com o banco de dados', [
                'connection' => $name,
                'message'    => $exception->getMessage(),
                'driver'     => $driver,
                'host'       => $write['host'],
                'dbname'     => $write['database'],
            ]);

            throw new \RuntimeException('Erro ao conectar ao banco de dados', 500, $exception);
        }
    }

    /**
     * Nome único de cada conexão: null, 'default' e o próprio nome da padrão
     * (ex.: 'mysql' quando default = 'mysql') apontam para a mesma.
     */
    public static function canonical_name(?string $name): string
    {
        $name = trim((string) $name);

        if ($name === '' || $name === 'default') {
            return 'default';
        }

        return $name === (string) config('system.database.default') ? 'default' : $name;
    }

    /**
     * Configuração resolvida de uma conexão.
     *
     * 'default' usa system.database.default: o nome de um bloco de driver
     * (system.database.mysql, como sempre foi) ou de uma conexão nomeada.
     * Outro nome procura em system.database.connections e, depois, num bloco de driver.
     *
     * @return array{driver: string, write: array{host: string, port: string, database: string, username: string, password: string}, reads: list<array{host: string, port: string, database: string, username: string, password: string}>, query_timeout: int, lock_timeout_ms: int, dblib: array<string, mixed>}
     */
    public static function settings(string $name): array
    {
        $target = $name === 'default' ? (string) config('system.database.default') : $name;
        $named  = config("system.database.connections.{$target}");

        if (is_array($named)) {
            // Conexão nomeada: tudo no mesmo array.
            $driver = (string) ($named['driver'] ?? '');
            $base   = $named;
            $read   = $named['read'] ?? null;
        } elseif (is_array(config("system.database.{$target}.connection"))) {
            // Bloco de driver (formato de sempre): system.database.{driver}.connection.
            $driver = $target;
            $base   = (array) config("system.database.{$target}.connection");
            $read   = config("system.database.{$target}.read");
            $named  = [];
        } elseif ($name === 'default') {
            // Sem bloco: mantém o comportamento antigo (conecta com o que houver).
            $driver = $target;
            $base   = [];
            $read   = null;
            $named  = [];
        } else {
            throw new \InvalidArgumentException("Conexão [{$name}] não configurada em system.database.connections.");
        }

        if (!in_array($driver, ['mysql', 'pgsql', 'sqlsrv', 'dblib'], true)) {
            throw new \InvalidArgumentException("Conexão [{$name}]: driver [{$driver}] não suportado (mysql, pgsql, sqlsrv ou dblib).");
        }

        $write = [
            'host'     => (string) ($base['host'] ?? ''),
            'port'     => (string) ($base['port'] ?? ''),
            'database' => (string) ($base['database'] ?? ''),
            'username' => (string) ($base['username'] ?? ''),
            'password' => (string) ($base['password'] ?? ''),
        ];

        $queryTimeout = $named['query_timeout_seconds']
            ?? config('system.database.query_timeout_seconds')
            ?? self::DEFAULT_QUERY_TIMEOUT_SECONDS;

        $lockTimeout = $named['lock_timeout_ms']
            ?? config('system.database.lock_timeout_ms')
            ?? self::DEFAULT_LOCK_TIMEOUT_MS;

        // dblib: charset/version no array da conexão nomeada, ou no bloco dblib.
        $dblib = is_array($named) && $named !== []
            ? array_intersect_key($named, ['charset' => true, 'version' => true])
            : (array) (config('system.database.dblib.connection') ?? []);

        // sqlsrv: encrypt/trust_server_certificate, do mesmo jeito.
        $sqlsrvKeys = ['encrypt' => true, 'trust_server_certificate' => true];
        $sqlsrv     = is_array($named) && $named !== []
            ? array_intersect_key($named, $sqlsrvKeys)
            : array_intersect_key((array) (config('system.database.sqlsrv.connection') ?? []), $sqlsrvKeys);

        return [
            'driver'          => $driver,
            'write'           => $write,
            'reads'           => self::read_configs($read, $write),
            'query_timeout'   => max(1, (int) $queryTimeout),
            'lock_timeout_ms' => max(0, (int) $lockTimeout),
            'dblib'           => $dblib,
            'sqlsrv'          => $sqlsrv,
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
     * @param mixed $read Valor de 'read' na configuração.
     * @param array{host: string, port: string, database: string, username: string, password: string} $write
     * @return list<array{host: string, port: string, database: string, username: string, password: string}>
     */
    private static function read_configs(mixed $read, array $write): array
    {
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
            unset($base['host']);
            $out = [];

            foreach ($hosts as $host) {
                $out[] = array_merge($base, ['host' => (string) $host]);
            }

            return $out;
        }

        return [array_merge($write, array_intersect_key($read, $write))];
    }

    /**
     * @param array{host: string, port: string, database: string, username: string, password: string} $cfg
     * @param array<string, mixed> $dblib  charset/version do PDO_DBLIB.
     * @param array<string, mixed> $sqlsrv encrypt/trust_server_certificate do pdo_sqlsrv.
     */
    private static function make_pdo(string $driver, array $cfg, int $queryTimeout, array $dblib = [], array $sqlsrv = []): PDO
    {
        $host     = $cfg['host'];
        $port     = $cfg['port'];
        $dbname   = $cfg['database'];
        $username = $cfg['username'];
        $password = $cfg['password'];

        $dsn = match ($driver) {
            'dblib'  => self::dblib_dsn($host, $port, $dbname, $dblib),
            'sqlsrv' => self::sqlsrv_dsn($host, $port, $dbname, $sqlsrv),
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

            // DECIMAL/NUMERIC menor que 1: sem isto o pdo_sqlsrv devolve '.30' em vez
            // de '0.30' (relatório e comparação de texto erram). Existe desde o 5.6.
            if (defined('PDO::SQLSRV_ATTR_FORMAT_DECIMALS')) {
                $options[PDO::SQLSRV_ATTR_FORMAT_DECIMALS] = true;
            }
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
     * Opções em $options (padrão: system.database.dblib.connection):
     *   - charset: padrão 'UTF-8', como o pdo_sqlsrv. Sem ele o FreeTDS usa o
     *     "client charset" do freetds.conf (muitas vezes ISO-8859-1) e acentos chegam
     *     quebrados. Use '' para deixar o freetds.conf decidir.
     *   - version: versão do protocolo TDS (7.4 para SQL Server 2012+, 7.3 para 2008,
     *     7.2 para 2005). Vazio = o que estiver no freetds.conf.
     *
     * @throws \InvalidArgumentException Se charset ou version tiverem caracteres inválidos.
     */
    public static function dblib_dsn(string $host, string $port, string $dbname, ?array $options = null): string
    {
        $options ??= (array) (config('system.database.dblib.connection') ?? []);

        $dsn = "dblib:host={$host}:{$port};dbname={$dbname}";

        $charset = array_key_exists('charset', $options) && $options['charset'] !== null
            ? trim((string) $options['charset'])
            : 'UTF-8';

        $version = trim((string) ($options['version'] ?? ''));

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
     * DSN do pdo_sqlsrv.
     *
     * Opções em $options (padrão: nenhuma, vale o padrão do driver ODBC):
     *   - encrypt: true/false, ou 'strict' (TDS 8). O ODBC Driver 18 cifra por padrão e
     *     confere o certificado; o 17 não cifra.
     *   - trust_server_certificate: true aceita o certificado próprio do servidor (o
     *     comum em SQL Server interno). Sem isso, o ODBC 18 recusa com "certificate
     *     verify failed". Prefira instalar o certificado no servidor da aplicação.
     *
     * @throws \InvalidArgumentException Se encrypt tiver um valor que não existe.
     */
    public static function sqlsrv_dsn(string $host, string $port, string $dbname, array $options = []): string
    {
        $dsn = "sqlsrv:Server={$host},{$port};Database={$dbname}";

        $encrypt = $options['encrypt'] ?? null;

        if ($encrypt !== null && $encrypt !== '') {
            // Do .env chega texto ('true'); do config, bool.
            $text = is_bool($encrypt) ? ($encrypt ? 'true' : 'false') : strtolower(trim((string) $encrypt));

            $value = match ($text) {
                '1', 'true', 'yes' => '1',
                '0', 'false', 'no' => '0',
                'strict'           => 'strict',
                default            => throw new \InvalidArgumentException(
                    "Valor inválido em system.database.sqlsrv.connection.encrypt: {$text} (use true, false ou 'strict')."
                ),
            };

            $dsn .= ";Encrypt={$value}";
        }

        $trust = $options['trust_server_certificate'] ?? null;

        if ($trust !== null && $trust !== '') {
            $dsn .= ';TrustServerCertificate=' . (filter_var($trust, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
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
     * Envolve o statement com span de execute quando o tracer está ligado, e com a
     * medição quando as métricas estão ligadas.
     *
     * @return \PDOStatement|traced_statement|false
     */
    public static function trace_statement(\PDOStatement|false $statement, string $sql): \PDOStatement|traced_statement|false
    {
        if ($statement === false || (!\MUCRM\engine\telemetry\tracer::enabled() && !\MUCRM\engine\telemetry\metrics::enabled())) {
            return $statement;
        }

        return new traced_statement($statement, $sql);
    }

    /**
     * Roda uma consulta dentro do span db.query e conta nas métricas
     * (db_queries_total e db_query_duration_ms, por operação).
     *
     * @template T
     * @param callable(): T $run
     * @return T
     */
    public static function measure_query(string $sql, callable $run): mixed
    {
        if (!\MUCRM\engine\telemetry\metrics::enabled()) {
            return \MUCRM\engine\telemetry\tracer::measure('db.query', $run, [
                'db.system'    => 'sql',
                'db.statement' => self::span_sql($sql),
            ]);
        }

        $labels = ['operation' => self::sql_operation($sql)];
        $start  = hrtime(true);
        $status = 'ok';

        try {
            return \MUCRM\engine\telemetry\tracer::measure('db.query', $run, [
                'db.system'    => 'sql',
                'db.statement' => self::span_sql($sql),
            ]);
        } catch (\Throwable $e) {
            $status = 'error';

            throw $e;
        } finally {
            \MUCRM\engine\telemetry\metrics::increment('db_queries_total', $labels + ['status' => $status]);
            \MUCRM\engine\telemetry\metrics::timing('db_query_duration_ms', (hrtime(true) - $start) / 1_000_000, $labels);
        }
    }

    /** select, insert, update, delete ou other: a primeira palavra do SQL (WITH conta como select). */
    public static function sql_operation(string $sql): string
    {
        if (preg_match('/^\s*(\w+)/', $sql, $m) !== 1) {
            return 'other';
        }

        $word = strtolower($m[1]);

        if ($word === 'with') {
            return preg_match('/\b(INSERT|UPDATE|DELETE|MERGE)\b/i', $sql, $w) === 1 ? strtolower($w[1]) : 'select';
        }

        return in_array($word, ['select', 'insert', 'update', 'delete', 'merge'], true) ? $word : 'other';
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
     * Injeta PDOs nos testes (SQLite em memória, etc.). Sem lock timeout.
     *
     * @param list<PDO> $reads
     * @param string    $name  Conexão a substituir ('default' ou uma nomeada).
     */
    public static function swap_for_test(PDO $write, array $reads = [], string $name = 'default'): connection_proxy
    {
        $name = self::canonical_name($name);

        $repair = static function (PDO $pdo, PDOException $exception): bool {
            return self::repaired_ansi_nulls_table($pdo, $exception);
        };

        return self::$instances[$name] = new connection_proxy(
            $write,
            array_values($reads),
            (string) $write->getAttribute(PDO::ATTR_DRIVER_NAME),
            $name,
            $repair,
            0
        );
    }

    /** Limpa as conexões em cache (testes). */
    public static function flush(): void
    {
        self::$instances    = [];
        self::$after_commit = [];
    }

    /**
     * Agenda um callback para depois do commit da transação de fora da conexão. Sem
     * transação aberta, roda na hora. Em rollback, o callback é descartado; no rollback
     * de uma transação aninhada, só os que ela agendou.
     *
     * @param callable(): void $callback
     * @param string|null      $connection Conexão cuja transação manda (padrão: a padrão).
     */
    public static function after_commit(callable $callback, ?string $connection = null): void
    {
        $name     = self::canonical_name($connection);
        $instance = self::$instances[$name] ?? null;
        $level    = $instance !== null && $instance->inTransaction() ? max(1, $instance->transaction_level()) : 0;

        // Na transação do teste (e fora de transação), não há commit para esperar.
        if ($level <= ($instance?->transaction_base() ?? 0)) {
            $callback();

            return;
        }

        self::$after_commit[$name][] = [$level, $callback];
    }

    /** @internal Commit da transação de fora: roda tudo o que foi agendado nela. */
    public static function run_after_commit(string $connection = 'default'): void
    {
        $callbacks = self::$after_commit[$connection] ?? [];
        unset(self::$after_commit[$connection]);

        foreach ($callbacks as [, $callback]) {
            $callback();
        }
    }

    /** @internal Rollback da transação de fora: descarta tudo o que foi agendado nela. */
    public static function clear_after_commit(string $connection = 'default'): void
    {
        unset(self::$after_commit[$connection]);
    }

    /** @internal Commit de um savepoint: o que ele agendou passa para o nível de cima. */
    public static function merge_after_commit_level(int $level, string $connection = 'default'): void
    {
        foreach (self::$after_commit[$connection] ?? [] as $i => [$scheduled, $callback]) {
            if ($scheduled >= $level) {
                self::$after_commit[$connection][$i] = [$level - 1, $callback];
            }
        }
    }

    /** @internal Rollback de um savepoint: descarta o que ele (e os de dentro) agendou. */
    public static function discard_after_commit_level(int $level, string $connection = 'default'): void
    {
        self::$after_commit[$connection] = array_values(array_filter(
            self::$after_commit[$connection] ?? [],
            static fn (array $item): bool => $item[0] < $level
        ));
    }

    /**
     * Aplica as opções de sessão do driver nesta conexão PDO.
     *
     * sqlsrv e dblib (os dois falam com o SQL Server) recebem os SET de
     * SQLSRV_SESSION_OPTIONS, e a sessão é conferida em seguida: se o servidor não
     * ficou com alguma opção, a conexão não é usada e o erro diz qual. MySQL,
     * PostgreSQL e os demais seguem sem alteração. Cada PDO novo (escrita, cada
     * leitura e toda reconexão por get_instance()) passa por aqui.
     *
     * @throws \RuntimeException Se um SET falhar ou o servidor não mantiver a opção.
     */
    private static function configure_session(PDO $pdo, string $driver): void
    {
        if (!in_array($driver, self::SQLSRV_DRIVERS, true)) {
            return;
        }

        foreach (self::SQLSRV_SESSION_OPTIONS as $statement) {
            try {
                $pdo->exec($statement);
            } catch (PDOException $exception) {
                throw self::session_error($driver, "o comando [{$statement}] falhou: " . $exception->getMessage(), $exception);
            }
        }

        try {
            $current = self::sqlsrv_session_options($pdo);
        } catch (PDOException $exception) {
            throw self::session_error($driver, 'não foi possível conferir a sessão: ' . $exception->getMessage(), $exception);
        }

        $wrong = [];

        foreach ($current as $option => $value) {
            $expected = self::SQLSRV_EXPECTED_OPTIONS[$option][0];

            if ($value !== $expected) {
                $wrong[] = "{$option} = " . ($value === null ? 'desconhecido' : ($value === 1 ? 'ON' : 'OFF'))
                    . ' (esperado ' . ($expected === 1 ? 'ON' : 'OFF') . ')';
            }
        }

        if ($wrong !== []) {
            throw self::session_error($driver, 'o servidor não manteve as opções: ' . implode(', ', $wrong));
        }
    }

    /**
     * Como a sessão desta PDO do SQL Server está agora: opção => 1 (ON), 0 (OFF) ou
     * null (o servidor não informou). Lê SESSIONPROPERTY e, para a opção que ele não
     * responder, o bit do @@OPTIONS (os dois existem desde o SQL Server 2000).
     *
     * @return array<string, int|null>
     */
    public static function sqlsrv_session_options(PDO $pdo): array
    {
        $columns = [];

        foreach (array_keys(self::SQLSRV_EXPECTED_OPTIONS) as $option) {
            // CAST: o SESSIONPROPERTY devolve sql_variant, que o FreeTDS não lê bem.
            $columns[] = "CAST(SESSIONPROPERTY('{$option}') AS int) AS [{$option}]";
        }

        $row = $pdo->query('SELECT ' . implode(', ', $columns) . ', @@OPTIONS AS [OPTIONS_BITS]')->fetch(PDO::FETCH_ASSOC);
        $row = is_array($row) ? array_change_key_case($row, CASE_UPPER) : [];
        $bits = isset($row['OPTIONS_BITS']) ? (int) $row['OPTIONS_BITS'] : null;

        $options = [];

        foreach (self::SQLSRV_EXPECTED_OPTIONS as $option => [, $bit]) {
            $value = $row[$option] ?? null;

            if ($value === null && $bits !== null) {
                $value = ($bits & $bit) === $bit ? 1 : 0;
            }

            $options[$option] = $value === null ? null : (int) $value;
        }

        return $options;
    }

    private static function session_error(string $driver, string $detail, ?\Throwable $previous = null): \RuntimeException
    {
        $message = "SQL Server ({$driver}): a sessão não ficou com as opções SET exigidas por índices filtrados: {$detail}";

        log::error($message, ['driver' => $driver]);

        return new \RuntimeException($message, 500, $previous);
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
    public static function pdo(?string $name = null): PDO
    {
        $pdo = self::get_instance($name)->getPdo();
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $pdo;
    }
}
