<?php

namespace MUCRM\engine\database;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\container;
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
 * A replica is a copy of the database used only for reading. Without one, reads and writes
 * share the same PDO. With system.database.{driver}.read, a SELECT outside a transaction goes
 * to the replica; writes, and everything inside DB::transaction(), go to the primary (the
 * main database).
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
 * On sqlsrv and dblib, the connection starts with the SET options that indexes need,
 * and right after that it checks whether they were accepted.
 */
final class connection
{
    /** @var array<string, connection_proxy> Open connections, by name ('default' is the default). */
    private static array $instances = [];

    /**
     * Maximum time (ms) waiting for a row that another transaction has locked, inside
     * DB::transaction(). SQL Server's default is -1 (wait forever): the request would never end.
     */
    public const DEFAULT_LOCK_TIMEOUT_MS = 8000;

    /** Maximum time for one query on pdo_sqlsrv, in seconds. */
    public const DEFAULT_QUERY_TIMEOUT_SECONDS = 30;

    /** @var array<string, list<array{0: int, 1: callable(): void}>> Functions to run after the commit, per connection and with the transaction level where they were scheduled. */
    private static array $after_commit = [];

    /**
     * SQL Server connection options needed to create indexes, including filtered ones
     * (an index with a WHERE, such as the unique one on queue_jobs.signature, which accepts null).
     *
     * A table remembers the ANSI_NULLS option of the connection that created it, and the index
     * is only accepted when the table and the CREATE INDEX have these options on. That is why
     * they are set on the connection, before any migration, and not in the migration file.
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
     * (FreeTDS). Both get the options above. A FreeTDS connection starts with
     * ANSI_NULLS, ANSI_PADDING, ANSI_WARNINGS, ARITHABORT, and CONCAT_NULL_YIELDS_NULL
     * off, and without them an INSERT into a table with a filtered index is rejected.
     *
     * @var list<string>
     */
    private const SQLSRV_DRIVERS = ['sqlsrv', 'dblib'];

    /**
     * Expected value of each option (1 on, 0 off) and its bit in @@OPTIONS, which is
     * read when the server does not answer through SESSIONPROPERTY.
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
     * The connection with this name: created on the first call, then the same one is reused.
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
                // Only opened on the first read: a replica that is down must not stop the writes.
                $reads[] = static function () use ($driver, $read, $settings): PDO {
                    $read_pdo = self::make_pdo($driver, $read, $settings['query_timeout'], $settings['dblib'], $settings['sqlsrv']);
                    self::configure_session($read_pdo, $driver);

                    return $read_pdo;
                };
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
     * One single name for each connection: null, 'default' and the default's own name
     * (e.g. 'mysql' when default = 'mysql') are the same connection.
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
     * Settings of a connection, read from the config and already completed.
     *
     * 'default' uses system.database.default: the name of a driver block
     * (system.database.mysql) or of a named connection.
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
            // Driver block: system.database.{driver}.connection.
            $driver = $target;
            $base   = (array) config("system.database.{$target}.connection");
            $read   = config("system.database.{$target}.read");
            $named  = [];
        } elseif ($name === 'default') {
            // There is no block with this name: try to connect with what the config has.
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

        // dblib: charset and version come from the named connection or from the dblib block.
        $dblib = is_array($named) && $named !== []
            ? array_intersect_key($named, ['charset' => true, 'version' => true])
            : (array) (config('system.database.dblib.connection') ?? []);

        // sqlsrv: encrypt and trust_server_certificate come from the same places.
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
     * Settings of each replica: the primary's, with what 'read' changes. Empty = no replica.
     *
     * Accepted formats:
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
     * Opens the PDO connection to the server.
     *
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
     * PDO options for each driver: errors as exceptions, rows as objects, time limit, and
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

            // On PDO_DBLIB, ATTR_TIMEOUT is the limit for the login and for every query.
            $options[PDO::ATTR_TIMEOUT] = $queryTimeout;

            // UNIQUEIDENTIFIER (the UUID type of SQL Server): without this option, PDO_DBLIB returns
            // 16 raw bytes in SQL Server's own order (the first three groups are reversed). They
            // cannot be sent back as a parameter, and bin2hex() of them is a different UUID. With the
            // option, the value comes as 36 uppercase characters, the same as in pdo_sqlsrv, and
            // works in WHERE and UPDATE.
            $stringifyUuid = self::dblib_stringify_uuid_attribute();

            if ($stringifyUuid !== null) {
                $options[$stringifyUuid] = true;
            }
        } elseif ($driver === 'sqlsrv') {
            $options[PDO::SQLSRV_ATTR_ENCODING] = PDO::SQLSRV_ENCODING_UTF8;

            // DECIMAL/NUMERIC smaller than 1: without this, pdo_sqlsrv returns '.30' instead
            // of '0.30', which breaks reports and text comparisons.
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
     * Builds the PDO_DBLIB (FreeTDS) DSN: the text with the server address and options.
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

            // These values go into the DSN: ';' or '=' would let them add another option.
            if (preg_match('/^[A-Za-z0-9_.\-]+$/', $value) !== 1) {
                throw new \InvalidArgumentException("Valor inválido em system.database.dblib.connection.{$option}: {$value}");
            }

            $dsn .= ";{$option}={$value}";
        }

        return $dsn;
    }

    /**
     * Builds the pdo_sqlsrv DSN: the text with the server address and options.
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
            // From .env it comes as text ('true'); from the config, as a boolean.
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
     * The PDO_DBLIB option that returns UNIQUEIDENTIFIER as text, or null when the extension
     * does not have it. In PHP 8.4 it is in Pdo\Dblib; before that, only in PDO.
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
     * Does this SQL only read? SELECT, SHOW, DESCRIBE, EXPLAIN and WITH, when they do not write or lock rows.
     */
    public static function is_read_sql(string $sql): bool
    {
        $sql = ltrim($sql);

        if (preg_match('/^(INSERT|UPDATE|DELETE|REPLACE|MERGE|CREATE|ALTER|DROP|TRUNCATE|GRANT|REVOKE|CALL|EXEC|EXECUTE|SET|DECLARE|BEGIN|COMMIT|ROLLBACK)\b/i', $sql) === 1) {
            return false;
        }

        // A SELECT that locks rows must run on the primary; SELECT ... INTO creates a table.
        if (preg_match('/^SELECT\b.*\b(FOR\s+(UPDATE|SHARE|NO\s+KEY\s+UPDATE)|UPDLOCK|INTO)\b/is', $sql) === 1) {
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
     * When tracing or metrics are on, wraps the statement so its execution is measured.
     * Otherwise returns the same statement.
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
     * Runs a query and measures it: a db.query entry in the tracing, plus the metrics
     * db_queries_total and db_query_duration_ms, separated by operation.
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

    /** select, insert, update, delete, merge or other: what the SQL does (a WITH that only reads counts as select). */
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

    /** The SQL in a single line, ready to be written to the tracing. */
    public static function span_sql(string $sql): string
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;

        if (strlen($sql) > 200) {
            return substr($sql, 0, 197) . '...';
        }

        return $sql;
    }

    /**
     * Uses the given PDOs as the connection (tests, for example SQLite in memory). No lock timeout.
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

    /**
     * @internal Transaction level of each open connection (0 = none open). The queue worker reads it before
     * a job and passes it to rollback_to_levels() afterwards.
     *
     * @return array<string, int>
     */
    public static function transaction_levels(): array
    {
        $levels = [];

        foreach (self::$instances as $name => $instance) {
            $levels[$name] = $instance->transaction_level();
        }

        return $levels;
    }

    /**
     * @internal Rolls back the transactions opened above those levels and not closed.
     *
     * @param array<string, int> $levels From transaction_levels(); a connection opened later counts as 0.
     * @return bool true if something had been left open.
     */
    public static function rollback_to_levels(array $levels): bool
    {
        $found = false;

        foreach (self::$instances as $name => $instance) {
            $level = $levels[$name] ?? 0;

            try {
                while ($instance->transaction_level() > $level) {
                    $found = true;
                    $instance->rollBack();
                }

                // Opened directly on the PDO, so the proxy did not count it.
                if ($level === 0 && $instance->inTransaction()) {
                    $found = true;
                    $instance->rollBack();
                }
            } catch (\Throwable $e) {
                // The connection is gone and the server undoes the transaction by itself: open another one next time.
                log::warning('Rollback falhou; a conexão será reaberta: ' . $e->getMessage(), ['connection' => $name]);
                self::forget($name);
            }
        }

        return $found;
    }

    /**
     * @internal Does this error mean that the server closed the connection (restart, wait_timeout, network)?
     */
    public static function lost_connection(\Throwable $e): bool
    {
        $signs = [
            'server has gone away',
            'Lost connection',
            'server closed the connection',
            'terminating connection',
            'no connection to the server',
            'could not receive data from server',
            'could not send data to server',
            'connection is no longer usable',
            'Communication link failure',
            'TCP Provider',
            'Error while sending',
            'SSL connection has been closed',
            'Adaptive Server connection failed',
            'Write to the server failed',
            'Read from the server failed',
            'DBPROCESS is dead',
        ];

        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (!$current instanceof PDOException) {
                continue;
            }

            foreach ($signs as $sign) {
                if (stripos($current->getMessage(), $sign) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @internal Forgets this connection: the next get_instance() opens a new one. Used when the
     * server closed it and the process keeps running (queue worker).
     */
    public static function forget(?string $name = null): void
    {
        $name = self::canonical_name($name);

        unset(self::$instances[$name], self::$after_commit[$name]);

        // Models and the DB facade read the default connection from the container.
        if ($name === 'default' && container::has('db')) {
            container::factory('db', static fn () => self::get_instance());
        }
    }

    /**
     * Lets reads use the replicas again. After a write, reads stay on the primary until the end
     * of the process; a worker calls this between one job and the next.
     */
    public static function forget_writes(): void
    {
        foreach (self::$instances as $instance) {
            $instance->forget_writes();
        }
    }

    /** Forgets all the open connections (tests). */
    public static function flush(): void
    {
        self::$instances    = [];
        self::$after_commit = [];
    }

    /**
     * Runs the callback after the commit of the outermost transaction. With no open
     * transaction, it runs right away. On a rollback it does not run; when only a nested
     * transaction is rolled back, only the callbacks scheduled inside it are dropped.
     *
     * @param callable(): void $callback
     * @param string|null      $connection Connection whose transaction it waits for (default: the default one).
     */
    public static function after_commit(callable $callback, ?string $connection = null): void
    {
        $name     = self::canonical_name($connection);
        $instance = self::$instances[$name] ?? null;
        $level    = $instance !== null && $instance->inTransaction() ? max(1, $instance->transaction_level()) : 0;

        // Outside a transaction, or in the one that a test opens, there is no commit to wait for.
        if ($level <= ($instance?->transaction_base() ?? 0)) {
            $callback();

            return;
        }

        self::$after_commit[$name][] = [$level, $callback];
    }

    /** @internal Called after the commit of the outermost transaction: runs everything that was scheduled. */
    public static function run_after_commit(string $connection = 'default'): void
    {
        $callbacks = self::$after_commit[$connection] ?? [];
        unset(self::$after_commit[$connection]);

        $first = null;

        // The data is already saved: an error in one callback must not stop the others.
        foreach ($callbacks as [, $callback]) {
            try {
                $callback();
            } catch (\Throwable $e) {
                if ($first === null) {
                    $first = $e;

                    continue;
                }

                log::error('Falha em outro callback depois do commit: ' . $e->getMessage(), [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }

        if ($first !== null) {
            throw $first;
        }
    }

    /** @internal Called after the rollback of the outermost transaction: drops everything that was scheduled. */
    public static function clear_after_commit(string $connection = 'default'): void
    {
        unset(self::$after_commit[$connection]);
    }

    /** @internal A nested transaction ended well: its callbacks now wait for the transaction outside it. */
    public static function merge_after_commit_level(int $level, string $connection = 'default'): void
    {
        foreach (self::$after_commit[$connection] ?? [] as $i => [$scheduled, $callback]) {
            if ($scheduled >= $level) {
                self::$after_commit[$connection][$i] = [$level - 1, $callback];
            }
        }
    }

    /** @internal A nested transaction was rolled back: drops the callbacks scheduled in it and inside it. */
    public static function discard_after_commit_level(int $level, string $connection = 'default'): void
    {
        self::$after_commit[$connection] = array_values(array_filter(
            self::$after_commit[$connection] ?? [],
            static fn (array $item): bool => $item[0] < $level
        ));
    }

    /**
     * Sets the options that the driver needs on a new connection.
     *
     * sqlsrv and dblib (both talk to SQL Server) receive the SETs of
     * SQLSRV_SESSION_OPTIONS, and the result is checked right after: if the server did not
     * keep an option, the connection is not used and the error says which one. MySQL,
     * PostgreSQL and the others need nothing. Every new PDO passes through here: write,
     * read and reconnection.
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
     * Current value of each option on this SQL Server connection: 1 (ON), 0 (OFF) or
     * null (the server did not say). Reads SESSIONPROPERTY and, when it does not
     * answer, the option's bit in @@OPTIONS.
     *
     * @return array<string, int|null>
     */
    public static function sqlsrv_session_options(PDO $pdo): array
    {
        $columns = [];

        foreach (array_keys(self::SQLSRV_EXPECTED_OPTIONS) as $option) {
            // CAST: SESSIONPROPERTY returns the sql_variant type, which FreeTDS does not read well.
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
     * A table remembers the ANSI_NULLS of the connection that created it. A later SET does not
     * change that, and a filtered index needs the option on. So this creates the table again on
     * this connection, keeping columns, primary key, indexes, foreign keys and rows.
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
            // The name of a primary key cannot repeat in the database. The copy starts without one and
            // gets the original name after the old table is removed.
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
     * Rows of a query as arrays.
     *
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
     * The table's indexes, each one with its columns.
     *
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
     * The foreign keys that leave this table or point to it.
     *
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

    /**
     * SQL that defines one column, to create the table again.
     *
     * @param array<string, mixed> $column
     */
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
     * The PDO object itself, for direct queries whose rows come as arrays.
     */
    public static function pdo(?string $name = null): PDO
    {
        $pdo = self::get_instance($name)->getPdo();
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $pdo;
    }
}
