<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\support\log;
use PDO;
use PDOException;

/**
 * Database connection, configured in system.database.
 *
 * Drivers: mysql (default), sqlsrv, dblib, and pgsql. get_instance() returns the proxy
 * (connection_proxy) used by the ORM and the DB facade: table(), select(), statement(),
 * transaction().
 *
 * With no replica, reads and writes share one PDO. With system.database.{driver}.read,
 * a SELECT outside a transaction goes to the replica; writes, and everything inside
 * DB::transaction(), go to the primary.
 *
 *   DB::transaction(function () {
 *       DB::table('accounts')->where('id', 1)->update(['balance' => 0]);
 *   });
 *
 * Named connections, so one request can talk to more than one database:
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
 * A driver block's name works too: with system.database.sqlsrv filled in,
 * DB::connection('sqlsrv') opens that connection.
 *
 * On sqlsrv and dblib, the session starts with the SET options indexes require,
 * and those are checked right after.
 */
final class connection
{
    /** @var array<string, connection_proxy> Open connections, by name ('default' is the default). */
    private static array $instances = [];

    /**
     * Maximum time (ms) spent waiting on a lock inside DB::transaction().
     * SQL Server's default is -1 (wait forever) — that becomes a request that never ends.
     */
    public const DEFAULT_LOCK_TIMEOUT_MS = 8000;

    /** Timeout de query PDO sqlsrv (segundos). */
    public const DEFAULT_QUERY_TIMEOUT_SECONDS = 30;

    /** @var array<string, list<array{0: int, 1: callable(): void}>> Callbacks after the outer commit, per connection and with the level they were scheduled at. */
    private static array $after_commit = [];

    /**
     * SQL Server session options for creating indexes, including filtered ones
     * (unique on a nullable column, such as queue_jobs.signature).
     *
     * A table stores the ANSI_NULLS of the session that created it. The next index
     * is accepted only when the table and the CREATE INDEX share these options — so
     * they are set on the connection, before any migration, not in the migration file.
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
     * Drivers that talk to SQL Server: pdo_sqlsrv (Microsoft ODBC) and pdo_dblib
     * (FreeTDS). Both get the options above. A FreeTDS session starts with
     * ANSI_NULLS, ANSI_PADDING, ANSI_WARNINGS, ARITHABORT, and CONCAT_NULL_YIELDS_NULL
     * off, and without them an INSERT into a table with a filtered index is rejected.
     *
     * @var list<string>
     */
    private const SQLSRV_DRIVERS = ['sqlsrv', 'dblib'];

    /**
     * How each option must sit on the session (1 on, 0 off), and its bit
     * in @@OPTIONS, used when the server does not report the option through SESSIONPROPERTY.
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
     * The connection proxy, created on the first call and reused after that.
     *
     * @param string|null $name Connection name; null or 'default' = the default.
     * @throws \RuntimeException When it cannot connect (details go to the log).
     * @throws \InvalidArgumentException When the connection is not configured.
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
     * Canonical name of each connection: null, 'default', and the default's own name
     * (e.g. 'mysql' when default = 'mysql') all point at the same one.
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
     * Resolved configuration of a connection.
     *
     * 'default' uses system.database.default: the name of a driver block
     * (system.database.mysql, as it always was) or of a named connection.
     * Any other name is looked up in system.database.connections and then in a driver block.
     *
     * @return array{driver: string, write: array{host: string, port: string, database: string, username: string, password: string}, reads: list<array{host: string, port: string, database: string, username: string, password: string}>, query_timeout: int, lock_timeout_ms: int, dblib: array<string, mixed>}
     */
    public static function settings(string $name): array
    {
        $target = $name === 'default' ? (string) config('system.database.default') : $name;
        $named  = config("system.database.connections.{$target}");

        if (is_array($named)) {
            // Named connection: everything in the same array.
            $driver = (string) ($named['driver'] ?? '');
            $base   = $named;
            $read   = $named['read'] ?? null;
        } elseif (is_array(config("system.database.{$target}.connection"))) {
            // Driver block (the usual shape): system.database.{driver}.connection.
            $driver = $target;
            $base   = (array) config("system.database.{$target}.connection");
            $read   = config("system.database.{$target}.read");
            $named  = [];
        } elseif ($name === 'default') {
            // No block: keep the old behavior (connect with whatever is there).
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

        // dblib: charset/version on the named connection's array, or on the dblib block.
        $dblib = is_array($named) && $named !== []
            ? array_intersect_key($named, ['charset' => true, 'version' => true])
            : (array) (config('system.database.dblib.connection') ?? []);

        // sqlsrv: encrypt/trust_server_certificate, the same way.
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
     * List of read overrides. Empty = use the primary.
     *
     * Formatos:
     *   'read' => [['host' => 'replica-1'], ['host' => 'replica-2']]
     *   'read' => ['host' => ['replica-1', 'replica-2']]
     *   'read' => ['host' => 'replica-1']
     *
     * @param mixed $read The 'read' value from configuration.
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
     * @param array<string, mixed> $dblib  PDO_DBLIB charset/version.
     * @param array<string, mixed> $sqlsrv pdo_sqlsrv encrypt/trust_server_certificate.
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
     * PDO options for each driver: errors as exceptions, fetch as object, timeout, and
     * whatever else that driver needs.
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

            // On PDO_DBLIB, ATTR_TIMEOUT applies to the login and to every query.
            $options[PDO::ATTR_TIMEOUT] = $queryTimeout;

            // UNIQUEIDENTIFIER: without this, PDO_DBLIB returns the raw 16 bytes, in SQL
            // Server's internal order (the first three groups reversed). Those bytes do not
            // go back as a parameter (PDO_DBLIB builds the value as quoted text) and
            // bin2hex() of them is a different UUID. With the option, it comes back as 36
            // uppercase characters, the same as pdo_sqlsrv, and that value works in WHERE/UPDATE.
            $stringifyUuid = self::dblib_stringify_uuid_attribute();

            if ($stringifyUuid !== null) {
                $options[$stringifyUuid] = true;
            }
        } elseif ($driver === 'sqlsrv') {
            $options[PDO::SQLSRV_ATTR_ENCODING] = PDO::SQLSRV_ENCODING_UTF8;

            // DECIMAL/NUMERIC smaller than 1: without this, pdo_sqlsrv returns '.30' instead
            // of '0.30' (reports and text comparisons go wrong). Available since 5.6.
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
     * PDO_DBLIB (FreeTDS) DSN.
     *
     * Options in $options (default: system.database.dblib.connection):
     *   - charset: default 'UTF-8', like pdo_sqlsrv. Without it FreeTDS uses the
     *     "client charset" from freetds.conf (often ISO-8859-1) and accents arrive
     *     broken. Use '' to let freetds.conf decide.
     *   - version: TDS protocol version (7.4 for SQL Server 2012+, 7.3 for 2008,
     *     7.2 for 2005). Empty = whatever is in freetds.conf.
     *
     * @throws \InvalidArgumentException When charset or version contain invalid characters.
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

            // These values go into the DSN: no ';' or '=' that would open another option.
            if (preg_match('/^[A-Za-z0-9_.\-]+$/', $value) !== 1) {
                throw new \InvalidArgumentException("Valor inválido em system.database.dblib.connection.{$option}: {$value}");
            }

            $dsn .= ";{$option}={$value}";
        }

        return $dsn;
    }

    /**
     * pdo_sqlsrv DSN.
     *
     * Options in $options (default: none, so the ODBC driver's default applies):
     *   - encrypt: true/false, or 'strict' (TDS 8). ODBC Driver 18 encrypts by default and
     *     checks the certificate; 17 does not encrypt.
     *   - trust_server_certificate: true accepts the server's own certificate (common
     *     on an internal SQL Server). Without it, ODBC 18 refuses with "certificate
     *     verify failed". Prefer installing the certificate on the application server.
     *
     * @throws \InvalidArgumentException When encrypt has a value that does not exist.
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
     * The PDO_DBLIB attribute that returns UNIQUEIDENTIFIER as text, or null when the
     * extension does not offer it. PHP 8.4 exposes it on Pdo\Dblib; before that, only on PDO.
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
     * SELECT / SHOW / DESCRIBE / EXPLAIN / WITH (no write) → a read.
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
     * Wraps the statement with an execute span when the tracer is on, and with
     * timing when metrics are on.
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
     * Runs a query inside the db.query span and records it in the metrics
     * (db_queries_total and db_query_duration_ms, by operation).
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
     * Injects PDOs in tests (in-memory SQLite, and so on). No lock timeout.
     *
     * @param list<PDO> $reads
     * @param string    $name  Connection to replace ('default' or a named one).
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

    /** Clears the cached connections (tests). */
    public static function flush(): void
    {
        self::$instances    = [];
        self::$after_commit = [];
    }

    /**
     * Schedules a callback for after the connection's outer transaction commits. With
     * no open transaction, it runs immediately. On rollback the callback is dropped; on
     * rollback of a nested transaction, only the ones it scheduled.
     *
     * @param callable(): void $callback
     * @param string|null      $connection Connection whose transaction is in charge (default: the default).
     */
    public static function after_commit(callable $callback, ?string $connection = null): void
    {
        $name     = self::canonical_name($connection);
        $instance = self::$instances[$name] ?? null;
        $level    = $instance !== null && $instance->inTransaction() ? max(1, $instance->transaction_level()) : 0;

        // In the test transaction (and outside a transaction), there is no commit to wait for.
        if ($level <= ($instance?->transaction_base() ?? 0)) {
            $callback();

            return;
        }

        self::$after_commit[$name][] = [$level, $callback];
    }

    /** @internal Outer transaction commit: runs everything scheduled on it. */
    public static function run_after_commit(string $connection = 'default'): void
    {
        $callbacks = self::$after_commit[$connection] ?? [];
        unset(self::$after_commit[$connection]);

        foreach ($callbacks as [, $callback]) {
            $callback();
        }
    }

    /** @internal Outer transaction rollback: drops everything scheduled on it. */
    public static function clear_after_commit(string $connection = 'default'): void
    {
        unset(self::$after_commit[$connection]);
    }

    /** @internal Savepoint commit: what it scheduled moves up one level. */
    public static function merge_after_commit_level(int $level, string $connection = 'default'): void
    {
        foreach (self::$after_commit[$connection] ?? [] as $i => [$scheduled, $callback]) {
            if ($scheduled >= $level) {
                self::$after_commit[$connection][$i] = [$level - 1, $callback];
            }
        }
    }

    /** @internal Savepoint rollback: drops what it (and the ones inside it) scheduled. */
    public static function discard_after_commit_level(int $level, string $connection = 'default'): void
    {
        self::$after_commit[$connection] = array_values(array_filter(
            self::$after_commit[$connection] ?? [],
            static fn (array $item): bool => $item[0] < $level
        ));
    }

    /**
     * Applies the driver's session options on this PDO connection.
     *
     * sqlsrv and dblib (both talk to SQL Server) get the SETs from
     * SQLSRV_SESSION_OPTIONS, and the session is checked right after: if the server did not
     * keep an option, the connection is not used and the error names which one. MySQL,
     * PostgreSQL, and the rest are left unchanged. Every new PDO (the write one, each
     * read one, and every reconnect from get_instance()) goes through here.
     *
     * @throws \RuntimeException When a SET fails or the server does not keep the option.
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
     * How this SQL Server PDO's session looks right now: option => 1 (ON), 0 (OFF), or
     * null (the server did not report it). Reads SESSIONPROPERTY and, for an option it does not
     * answer, the @@OPTIONS bit (both have existed since SQL Server 2000).
     *
     * @return array<string, int|null>
     */
    public static function sqlsrv_session_options(PDO $pdo): array
    {
        $columns = [];

        foreach (array_keys(self::SQLSRV_EXPECTED_OPTIONS) as $option) {
            // CAST: SESSIONPROPERTY returns sql_variant, which FreeTDS does not read well.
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
     * A table stores the ANSI_NULLS of the session that created it. A later SET does not change
     * that, and a filtered index requires the option on. Recreates the table on this session
     * (already configured), keeping columns, the key, indexes, foreign keys, and rows.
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
            // The primary key name is unique in the database. The copy is born unnamed and gets the original
            // back after the old table is gone.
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
     * Raw PDO (associative mode) for direct queries.
     */
    public static function pdo(?string $name = null): PDO
    {
        $pdo = self::get_instance($name)->getPdo();
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $pdo;
    }
}
