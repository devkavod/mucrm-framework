<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\database\migrations\migrator;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Opções SET do SQL Server na conexão PDO, na mesma sessão que cria tabela e índice.
 */
class sqlsrv_session_test extends TestCase
{
    private mixed $databaseConfig = null;

    protected function setUp(): void
    {
        $this->databaseConfig = config::get('system.database');
    }

    protected function tearDown(): void
    {
        $this->reset_connection();
        config::set('system.database', $this->databaseConfig);
        schema::pretend(false);
    }

    public function test_sqlsrv_options_match_the_set_required_for_indexes(): void
    {
        $this->assertSame([
            'SET ANSI_NULLS ON',
            'SET QUOTED_IDENTIFIER ON',
            'SET ANSI_PADDING ON',
            'SET ANSI_WARNINGS ON',
            'SET ARITHABORT ON',
            'SET CONCAT_NULL_YIELDS_NULL ON',
            'SET NUMERIC_ROUNDABORT OFF',
        ], $this->options());
    }

    public function test_sqlsrv_runs_every_option_on_that_pdo(): void
    {
        $pdo = new recording_pdo();

        $this->configure($pdo, 'sqlsrv');

        $this->assertSame($this->options(), $pdo->executed);
    }

    public function test_other_drivers_do_not_run_sqlsrv_options(): void
    {
        foreach (['mysql', 'pgsql', 'dblib', 'sqlite', ''] as $driver) {
            $pdo = new recording_pdo();

            $this->configure($pdo, $driver);

            $this->assertSame([], $pdo->executed, "Driver {$driver} não deve receber SET do SQL Server.");
        }
    }

    public function test_each_new_pdo_receives_the_options_again(): void
    {
        $first  = new recording_pdo();
        $second = new recording_pdo();

        $this->configure($first, 'sqlsrv');
        $this->configure($second, 'sqlsrv');

        $this->assertNotSame($first, $second);
        $this->assertSame($this->options(), $first->executed);
        $this->assertSame($this->options(), $second->executed);
    }

    public function test_jobs_ddl_is_executed_on_the_pdo_that_already_has_the_options(): void
    {
        $pdo = new recording_pdo();
        $this->configure($pdo, 'sqlsrv');

        $blueprint = new blueprint('queue_jobs', 'create');
        $blueprint->id();
        $blueprint->string('queue', 100)->default('default');
        $blueprint->string('signature')->nullable()->unique();
        $blueprint->long_text('payload');
        $blueprint->integer('attempts')->default(0);
        $blueprint->date_time('reserved_at')->nullable();
        $blueprint->date_time('available_at');
        $blueprint->date_time('created_at')->use_current();
        $blueprint->long_text('last_error')->nullable();
        $blueprint->index(['reserved_at', 'available_at']);

        foreach (schema::compile($blueprint, 'sqlsrv') as $sql) {
            $pdo->exec($sql);
        }

        $options = $this->options();
        $this->assertSame($options, array_slice($pdo->executed, 0, count($options)));

        $ddl = implode("\n", array_slice($pdo->executed, count($options)));
        $this->assertStringContainsString('CREATE TABLE [queue_jobs]', $ddl);
        $this->assertStringContainsString(
            'CREATE UNIQUE INDEX [queue_jobs_signature_unique] ON [queue_jobs] ([signature]) WHERE [signature] IS NOT NULL',
            $ddl
        );
        $this->assertStringContainsString(
            'CREATE INDEX [queue_jobs_reserved_at_available_at_index] ON [queue_jobs] ([reserved_at], [available_at])',
            $ddl
        );
    }

    public function test_get_instance_configures_the_pdo_before_publishing_it(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(connection::class))->getFileName());

        $this->assertMatchesRegularExpression(
            '/\$pdo\s*=\s*new PDO\([\s\S]*?self::configure_session\(\$pdo,\s*\$driver\)[\s\S]*?self::\$pdo\s*=\s*\$pdo[\s\S]*?self::\$instance\s*=\s*new class \(\$pdo, \$repair\)/',
            $source
        );
    }

    public function test_mysql_connection_does_not_send_sqlsrv_options_and_migrates(): void
    {
        $admin = $this->admin_pdo('MYSQL');
        $database = 'mucrm_sess_' . bin2hex(random_bytes(4));

        $admin->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        try {
            $this->use_database('mysql', $this->mysql_host(), $this->mysql_port(), $database, $this->credential('MYSQL', 'USER'), $this->credential('MYSQL', 'PASS'));

            $db = connection::get_instance();
            $this->assertSame('mysql', $db->getAttribute(PDO::ATTR_DRIVER_NAME));
            $this->assertSame(1, (int) $db->select('SELECT 1 AS ok')[0]->ok);

            $dir = $this->write_migrations();
            $ran = (new migrator($dir))->run();

            $this->assertSame([
                '2024_01_01_000001_create_session_probe_table',
                '2024_01_01_000002_create_mucrm_jobs_table',
            ], $ran);
            $this->assertTrue(schema::has_table('session_probe'));
            $this->assertTrue(schema::has_table('queue_jobs'));
            $this->assertTrue(schema::has_table('migration_history'));

            $pdoId = spl_object_id(connection::pdo());
            $this->reset_connection();
            $this->use_database('mysql', $this->mysql_host(), $this->mysql_port(), $database, $this->credential('MYSQL', 'USER'), $this->credential('MYSQL', 'PASS'));

            $again = connection::get_instance();
            $this->assertNotSame($pdoId, spl_object_id($again->getPdo()));
            $this->assertSame(1, (int) $again->select('SELECT 1 AS ok')[0]->ok);
        } finally {
            $this->reset_connection();
            $admin->exec('DROP DATABASE IF EXISTS `' . $database . '`');
        }
    }

    public function test_sqlsrv_migration_runs_on_the_session_that_received_the_options(): void
    {
        $admin = $this->admin_pdo('SQLSRV');
        [$host, $port] = $this->sqlsrv_server();
        $database = 'mucrm_sess_' . bin2hex(random_bytes(4));

        $admin->exec('CREATE DATABASE [' . $database . ']');

        try {
            $this->use_database('sqlsrv', $host, $port, $database, $this->credential('SQLSRV', 'USER'), $this->credential('SQLSRV', 'PASS'));

            $this->assertSessionOptions(connection::get_instance());

            $dir = $this->write_migrations();
            $ran = (new migrator($dir))->run();

            $this->assertSame([
                '2024_01_01_000001_create_session_probe_table',
                '2024_01_01_000002_create_mucrm_jobs_table',
            ], $ran);
            $this->assertTrue(schema::has_table('session_probe'));
            $this->assertTrue(schema::has_table('queue_jobs'));

            $indexes = connection::get_instance()->select(
                "SELECT i.name AS name, i.is_primary_key AS is_primary_key, i.has_filter AS has_filter, i.filter_definition AS filter_definition
                 FROM sys.indexes i
                 INNER JOIN sys.tables t ON t.object_id = i.object_id
                 WHERE t.name = 'queue_jobs' AND i.name IS NOT NULL"
            );
            $byName = [];
            foreach ($indexes as $index) {
                $fields = $this->fields($index);
                $byName[(string) $fields['name']] = $fields;
            }

            $primary = array_values(array_filter(
                $byName,
                static fn (array $index): bool => (int) $index['is_primary_key'] === 1
            ));
            $this->assertCount(1, $primary);
            $this->assertArrayHasKey('queue_jobs_signature_unique', $byName);
            $this->assertSame(1, (int) $byName['queue_jobs_signature_unique']['has_filter']);
            $this->assertStringContainsString('signature', strtolower((string) $byName['queue_jobs_signature_unique']['filter_definition']));
            $this->assertArrayHasKey('queue_jobs_reserved_at_available_at_index', $byName);

            $firstId = spl_object_id(connection::pdo());
            $this->reset_connection();
            $this->use_database('sqlsrv', $host, $port, $database, $this->credential('SQLSRV', 'USER'), $this->credential('SQLSRV', 'PASS'));

            $reconnected = connection::get_instance();
            $this->assertNotSame($firstId, spl_object_id($reconnected->getPdo()));
            $this->assertSessionOptions($reconnected);

            // Índice filtrado recusa INSERT quando a sessão nova perde as opções SET.
            $reconnected->statement(
                "INSERT INTO queue_jobs (payload, available_at, signature) VALUES (N'{}', GETDATE(), N'sess-check')"
            );
            $rows = $reconnected->select('SELECT signature FROM queue_jobs');
            $this->assertSame('sess-check', (string) $this->fields($rows[0])['signature']);
        } finally {
            $this->reset_connection();

            try {
                $admin->exec('ALTER DATABASE [' . $database . '] SET SINGLE_USER WITH ROLLBACK IMMEDIATE');
            } catch (\Throwable) {
                // A conexão do teste já foi fechada; segue para o DROP.
            }

            $admin->exec('DROP DATABASE [' . $database . ']');
        }
    }

    /** @return array<string, mixed> */
    private function fields(object $row): array
    {
        $fields = [];

        foreach (get_object_vars($row) as $key => $value) {
            $fields[strtolower((string) $key)] = $value;
        }

        return $fields;
    }

    private function assertSessionOptions(object $db): void
    {
        $row = $this->fields($db->select(
            "SELECT
                SESSIONPROPERTY('ANSI_NULLS') AS ansi_nulls,
                SESSIONPROPERTY('QUOTED_IDENTIFIER') AS quoted_identifier,
                SESSIONPROPERTY('ANSI_PADDING') AS ansi_padding,
                SESSIONPROPERTY('ANSI_WARNINGS') AS ansi_warnings,
                SESSIONPROPERTY('ARITHABORT') AS arithabort,
                SESSIONPROPERTY('CONCAT_NULL_YIELDS_NULL') AS concat_null_yields_null,
                SESSIONPROPERTY('NUMERIC_ROUNDABORT') AS numeric_roundabort"
        )[0]);

        $this->assertSame(1, (int) $row['ansi_nulls']);
        $this->assertSame(1, (int) $row['quoted_identifier']);
        $this->assertSame(1, (int) $row['ansi_padding']);
        $this->assertSame(1, (int) $row['ansi_warnings']);
        $this->assertSame(1, (int) $row['arithabort']);
        $this->assertSame(1, (int) $row['concat_null_yields_null']);
        $this->assertSame(0, (int) $row['numeric_roundabort']);
    }

    private function write_migrations(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mucrm-sess-' . bin2hex(random_bytes(4));
        mkdir($dir);

        file_put_contents($dir . '/2024_01_01_000001_create_session_probe_table.php', <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create('session_probe', function (blueprint $table) {
            $table->id();
            $table->string('name');
            $table->index('name');
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('session_probe');
    }
};
PHP);

        file_put_contents($dir . '/2024_01_01_000002_create_mucrm_jobs_table.php', <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('queue_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100)->default('default');
            $table->string('signature')->nullable()->unique();
            $table->long_text('payload');
            $table->integer('attempts')->default(0);
            $table->date_time('reserved_at')->nullable();
            $table->date_time('available_at');
            $table->date_time('created_at')->use_current();
            $table->long_text('last_error')->nullable();

            $table->index(['reserved_at', 'available_at']);
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('queue_jobs');
    }
};
PHP);

        return $dir;
    }

    private function use_database(string $driver, string $host, string $port, string $database, string $username, string $password): void
    {
        config::set('system.database.default', $driver);
        config::set('system.database.' . $driver . '.connection.host', $host);
        config::set('system.database.' . $driver . '.connection.port', $port);
        config::set('system.database.' . $driver . '.connection.database', $database);
        config::set('system.database.' . $driver . '.connection.username', $username);
        config::set('system.database.' . $driver . '.connection.password', $password);
        config::set('system.environment', 'local');
        $this->reset_connection();
    }

    private function reset_connection(): void
    {
        foreach (['instance', 'pdo'] as $name) {
            (new ReflectionProperty(connection::class, $name))->setValue(null, null);
        }
    }

    private function admin_pdo(string $driver): PDO
    {
        $dsn = getenv('MUCRM_TEST_' . $driver . '_DSN');

        if (!$dsn) {
            $this->markTestSkipped("Defina MUCRM_TEST_{$driver}_DSN para testar contra um banco real.");
        }

        return new PDO($dsn, getenv('MUCRM_TEST_' . $driver . '_USER') ?: null, getenv('MUCRM_TEST_' . $driver . '_PASS') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private function credential(string $driver, string $key): string
    {
        $value = getenv('MUCRM_TEST_' . $driver . '_' . $key);

        return $value === false ? '' : $value;
    }

    private function mysql_host(): string
    {
        $dsn = (string) getenv('MUCRM_TEST_MYSQL_DSN');

        if (preg_match('/host=([^;]+)/i', $dsn, $match) !== 1) {
            $this->fail('MUCRM_TEST_MYSQL_DSN sem host=.');
        }

        return $match[1];
    }

    private function mysql_port(): string
    {
        $dsn = (string) getenv('MUCRM_TEST_MYSQL_DSN');

        if (preg_match('/port=([^;]+)/i', $dsn, $match) === 1) {
            return $match[1];
        }

        return '3306';
    }

    /** @return array{0: string, 1: string} */
    private function sqlsrv_server(): array
    {
        $dsn = (string) getenv('MUCRM_TEST_SQLSRV_DSN');

        if (preg_match('/Server=([^;]+)/i', $dsn, $match) !== 1) {
            $this->fail('MUCRM_TEST_SQLSRV_DSN sem Server=.');
        }

        $server = $match[1];

        if (str_contains($server, ',')) {
            [$host, $port] = explode(',', $server, 2);

            return [trim($host), trim($port)];
        }

        return [trim($server), '1433'];
    }

    /** @return list<string> */
    private function options(): array
    {
        $constant = (new ReflectionClass(connection::class))->getReflectionConstant('SQLSRV_SESSION_OPTIONS');
        $this->assertNotFalse($constant);
        $this->assertTrue($constant->isPrivate());

        /** @var list<string> $value */
        $value = $constant->getValue();

        return $value;
    }

    private function configure(PDO $pdo, string $driver): void
    {
        (new ReflectionMethod(connection::class, 'configure_session'))->invoke(null, $pdo, $driver);
    }
}

/**
 * PDO que guarda cada exec() em vez de mandar SET/DDL do SQL Server ao SQLite.
 */
final class recording_pdo extends PDO
{
    /** @var list<string> */
    public array $executed = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function exec(string $statement): int|false
    {
        $this->executed[] = $statement;

        return 0;
    }
}
