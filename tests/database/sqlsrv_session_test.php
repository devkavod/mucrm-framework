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
        foreach (['mysql', 'pgsql', 'sqlite', ''] as $driver) {
            $pdo = new recording_pdo();

            $this->configure($pdo, $driver);

            $this->assertSame([], $pdo->executed, "Driver {$driver} não deve receber SET do SQL Server.");
            $this->assertSame([], $pdo->queries, "Driver {$driver} não deve conferir a sessão do SQL Server.");
        }
    }

    public function test_dblib_receives_the_same_options_and_checks_the_session(): void
    {
        // O FreeTDS abre a sessão com ANSI_NULLS, ANSI_PADDING, ANSI_WARNINGS, ARITHABORT e
        // CONCAT_NULL_YIELDS_NULL desligados: sem os SET, o INSERT com índice filtrado falha.
        $pdo = new recording_pdo();

        $this->configure($pdo, 'dblib');

        $this->assertSame($this->options(), $pdo->executed);
        $this->assertCount(1, $pdo->queries);
        $this->assertStringContainsString("CAST(SESSIONPROPERTY('ANSI_NULLS') AS int)", $pdo->queries[0]);
        $this->assertStringContainsString('@@OPTIONS', $pdo->queries[0]);
    }

    public function test_option_the_server_did_not_keep_is_a_clear_error(): void
    {
        foreach (['sqlsrv', 'dblib'] as $driver) {
            $pdo = new recording_pdo();
            $pdo->session['ARITHABORT']         = 0;
            $pdo->session['NUMERIC_ROUNDABORT'] = 1;

            try {
                $this->configure($pdo, $driver);
                $this->fail('Sessão sem as opções deveria lançar.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString("SQL Server ({$driver})", $e->getMessage());
                $this->assertStringContainsString('ARITHABORT = OFF (esperado ON)', $e->getMessage());
                $this->assertStringContainsString('NUMERIC_ROUNDABORT = ON (esperado OFF)', $e->getMessage());
                $this->assertStringNotContainsString('ANSI_NULLS', $e->getMessage());
            }
        }
    }

    public function test_set_that_fails_names_the_option(): void
    {
        $pdo = new recording_pdo();
        $pdo->fail_on = 'SET ANSI_PADDING ON';

        try {
            $this->configure($pdo, 'dblib');
            $this->fail('SET recusado deveria lançar.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('o comando [SET ANSI_PADDING ON] falhou', $e->getMessage());
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    public function test_session_check_that_fails_is_a_clear_error(): void
    {
        $pdo = new recording_pdo();
        $pdo->fail_query = true;

        try {
            $this->configure($pdo, 'dblib');
            $this->fail('Conferência recusada deveria lançar.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('SQL Server (dblib)', $e->getMessage());
            $this->assertStringContainsString('não foi possível conferir a sessão', $e->getMessage());
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    public function test_options_bits_are_used_when_sessionproperty_does_not_answer(): void
    {
        // Bits do @@OPTIONS: ANSI_WARNINGS 8, ANSI_PADDING 16, ANSI_NULLS 32, ARITHABORT 64,
        // QUOTED_IDENTIFIER 256, CONCAT_NULL_YIELDS_NULL 4096 (NUMERIC_ROUNDABORT 8192 desligado).
        $pdo = new recording_pdo();
        $pdo->session = array_fill_keys(array_keys($pdo->session), null);
        $pdo->bits    = 8 | 16 | 32 | 64 | 256 | 4096;

        $this->configure($pdo, 'dblib');

        $this->assertSame([
            'ANSI_NULLS'              => 1,
            'QUOTED_IDENTIFIER'       => 1,
            'ANSI_PADDING'            => 1,
            'ANSI_WARNINGS'           => 1,
            'ARITHABORT'              => 1,
            'CONCAT_NULL_YIELDS_NULL' => 1,
            'NUMERIC_ROUNDABORT'      => 0,
        ], connection::sqlsrv_session_options($pdo));

        // Sem o bit do QUOTED_IDENTIFIER, o erro aponta ele.
        $pdo->bits = 8 | 16 | 32 | 64 | 4096;
        $this->expectExceptionMessage('QUOTED_IDENTIFIER = OFF (esperado ON)');
        $this->configure($pdo, 'dblib');
    }

    public function test_freetds_like_session_is_fixed_and_accepts_insert_with_filtered_index(): void
    {
        $admin = $this->admin_pdo('SQLSRV');
        $database = 'mucrm_sess_' . bin2hex(random_bytes(4));
        $dsn = (string) preg_replace('/Database=[^;]+/i', 'Database=' . $database, (string) getenv('MUCRM_TEST_SQLSRV_DSN'));

        $admin->exec('CREATE DATABASE [' . $database . ']');

        try {
            // A tabela do fórum, criada pela migration numa sessão configurada.
            $migration = new PDO($dsn, $this->credential('SQLSRV', 'USER') ?: null, $this->credential('SQLSRV', 'PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->configure($migration, 'sqlsrv');
            $migration->exec('CREATE TABLE mucrm_forum_members (id INT IDENTITY PRIMARY KEY, account NVARCHAR(50) NOT NULL, nickname NVARCHAR(50) NULL, role_id INT NOT NULL)');
            $migration->exec('CREATE UNIQUE INDEX mucrm_forum_members_nickname_unique ON mucrm_forum_members (nickname) WHERE nickname IS NOT NULL');
            $migration = null;

            // A requisição HTTP: sessão nova no estado em que o FreeTDS entrega.
            $web = new PDO($dsn, $this->credential('SQLSRV', 'USER') ?: null, $this->credential('SQLSRV', 'PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            foreach (['ANSI_NULLS', 'ANSI_PADDING', 'ANSI_WARNINGS', 'ARITHABORT', 'CONCAT_NULL_YIELDS_NULL'] as $option) {
                $web->exec("SET {$option} OFF");
            }

            $insert = "INSERT INTO mucrm_forum_members (account, role_id) VALUES (N'cliente-1', 1)";

            try {
                $web->exec($insert);
                $this->fail('Sem os SET, o SQL Server deveria recusar o INSERT.');
            } catch (\PDOException $e) {
                $this->assertStringContainsString('INSERT failed because the following SET options have incorrect settings', $e->getMessage());
            }

            $this->configure($web, 'dblib');

            $this->assertSame(['ANSI_NULLS' => 1, 'QUOTED_IDENTIFIER' => 1, 'ANSI_PADDING' => 1, 'ANSI_WARNINGS' => 1, 'ARITHABORT' => 1, 'CONCAT_NULL_YIELDS_NULL' => 1, 'NUMERIC_ROUNDABORT' => 0], connection::sqlsrv_session_options($web));

            $web->exec($insert);
            $web->exec("INSERT INTO mucrm_forum_members (account, role_id) VALUES (N'cliente-2', 1)");
            $web->exec("INSERT INTO mucrm_forum_members (account, nickname, role_id) VALUES (N'cliente-3', N'Mercado Bom Preço', 1)");

            try {
                $web->exec("INSERT INTO mucrm_forum_members (account, nickname, role_id) VALUES (N'cliente-4', N'Mercado Bom Preço', 1)");
                $this->fail('O índice filtrado deveria barrar o nickname repetido.');
            } catch (\PDOException $e) {
                $this->assertStringContainsString('mucrm_forum_members_nickname_unique', $e->getMessage());
            }

            $this->assertSame(3, (int) $web->query('SELECT COUNT(*) FROM mucrm_forum_members')->fetchColumn());
            $web = null;
        } finally {
            try {
                $admin->exec('ALTER DATABASE [' . $database . '] SET SINGLE_USER WITH ROLLBACK IMMEDIATE');
            } catch (\Throwable) {
            }

            $admin->exec('DROP DATABASE [' . $database . ']');
        }
    }

    public function test_sqlsrv_write_and_read_connections_are_checked(): void
    {
        $admin = $this->admin_pdo('SQLSRV');
        [$host, $port] = $this->sqlsrv_server();
        $database = 'mucrm_sess_' . bin2hex(random_bytes(4));

        $admin->exec('CREATE DATABASE [' . $database . ']');

        try {
            $this->use_database('sqlsrv', $host, $port, $database, $this->credential('SQLSRV', 'USER'), $this->credential('SQLSRV', 'PASS'));
            // Duas réplicas de leitura (o mesmo servidor, para o teste).
            config::set('system.database.sqlsrv.read', ['host' => [$host, $host]]);
            $this->reset_connection();

            $db = connection::get_instance();
            $reads = (new ReflectionProperty($db, 'reads'))->getValue($db);

            $this->assertCount(2, $reads);
            $this->assertSessionOptions($db);

            // A réplica só abre na primeira leitura: aqui abre as duas para conferir a sessão.
            $reads = array_map(static fn ($read) => $read instanceof \Closure ? $read() : $read, $reads);

            foreach ([$db->getPdo(), ...$reads] as $pdo) {
                $this->assertSame(
                    ['ANSI_NULLS' => 1, 'QUOTED_IDENTIFIER' => 1, 'ANSI_PADDING' => 1, 'ANSI_WARNINGS' => 1, 'ARITHABORT' => 1, 'CONCAT_NULL_YIELDS_NULL' => 1, 'NUMERIC_ROUNDABORT' => 0],
                    connection::sqlsrv_session_options($pdo)
                );
            }

            // Reconexão: PDOs novos, conferidos de novo.
            $first = $db->getPdo();
            $this->reset_connection();
            $again = connection::get_instance();

            $this->assertNotSame($first, $again->getPdo());
            $this->assertSessionOptions($again);
        } finally {
            config::set('system.database.sqlsrv.read', null);
            $this->reset_connection();

            try {
                $admin->exec('ALTER DATABASE [' . $database . '] SET SINGLE_USER WITH ROLLBACK IMMEDIATE');
            } catch (\Throwable) {
            }

            $admin->exec('DROP DATABASE [' . $database . ']');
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
            '/\$pdo\s*=\s*self::make_pdo\(\$driver,\s*\$write[^)]*\)[\s\S]*?self::configure_session\(\$pdo,\s*\$driver\)[\s\S]*?self::\$instances\[\$name\]\s*=\s*new connection_proxy\(/',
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

            $firstPdo = connection::pdo();
            $this->reset_connection();
            $this->use_database('sqlsrv', $host, $port, $database, $this->credential('SQLSRV', 'USER'), $this->credential('SQLSRV', 'PASS'));

            $reconnected = connection::get_instance();
            $this->assertNotSame($firstPdo, $reconnected->getPdo());
            $this->assertSessionOptions($reconnected);

            // Índice filtrado recusa INSERT quando a sessão nova perde as opções SET.
            $reconnected->statement(
                "INSERT INTO queue_jobs (payload, available_at, signature) VALUES (N'{}', GETDATE(), N'sess-check')"
            );
            $rows = $reconnected->select('SELECT signature FROM queue_jobs');
            $this->assertSame('sess-check', (string) $this->fields($rows[0])['signature']);
        } finally {
            config::set('system.database.sqlsrv.read', null);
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

        // ODBC Driver 18: o servidor de teste tem certificado próprio, como o DSN do teste diz.
        if ($driver === 'sqlsrv' && stripos((string) getenv('MUCRM_TEST_SQLSRV_DSN'), 'TrustServerCertificate=1') !== false) {
            config::set('system.database.sqlsrv.connection.trust_server_certificate', true);
        }

        $this->reset_connection();
    }

    private function reset_connection(): void
    {
        connection::flush();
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
 * PDO que guarda cada exec() em vez de mandar SET/DDL do SQL Server ao SQLite, e
 * responde a conferência da sessão com $session e $bits (o "servidor").
 */
final class recording_pdo extends PDO
{
    /** @var list<string> */
    public array $executed = [];

    /** @var list<string> */
    public array $queries = [];

    /** @var array<string, int|null> O que o SESSIONPROPERTY devolve (null: não informa). */
    public array $session = [
        'ANSI_NULLS'              => 1,
        'QUOTED_IDENTIFIER'       => 1,
        'ANSI_PADDING'            => 1,
        'ANSI_WARNINGS'           => 1,
        'ARITHABORT'              => 1,
        'CONCAT_NULL_YIELDS_NULL' => 1,
        'NUMERIC_ROUNDABORT'      => 0,
    ];

    /** O @@OPTIONS do "servidor". */
    public int $bits = 0;

    /** exec() deste comando lança, como um servidor que recusa o SET. */
    public ?string $fail_on = null;

    /** query() lança, como um servidor que não responde a conferência. */
    public bool $fail_query = false;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function exec(string $statement): int|false
    {
        if ($statement === $this->fail_on) {
            throw new \PDOException("SQLSTATE[HY000]: comando recusado: {$statement}");
        }

        $this->executed[] = $statement;

        return 0;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $this->queries[] = $query;

        if ($this->fail_query) {
            throw new \PDOException('SQLSTATE[HY000]: conferência recusada');
        }

        $columns = [];

        foreach ($this->session as $option => $value) {
            $columns[] = ($value === null ? 'NULL' : (int) $value) . ' AS ' . $option;
        }

        return parent::query('SELECT ' . implode(', ', $columns) . ', ' . $this->bits . ' AS OPTIONS_BITS');
    }
}
