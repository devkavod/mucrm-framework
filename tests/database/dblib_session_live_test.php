<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\database\connection;
use MUCRM\engine\database\migrations\migrator;
use MUCRM\engine\database\schema as model;
use MUCRM\engine\eloquent\concerns\has_uuids;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Sessão do PDO_DBLIB (FreeTDS) contra um SQL Server REAL (opcional).
 *
 *   MUCRM_TEST_DBLIB_DSN="dblib:host=localhost:1433;dbname=tempdb;charset=UTF-8"
 *   MUCRM_TEST_DBLIB_USER   MUCRM_TEST_DBLIB_PASS   (login SQL: o FreeTDS não usa login do Windows)
 *
 * O FreeTDS abre a sessão com ANSI_NULLS, ANSI_PADDING, ANSI_WARNINGS, ARITHABORT e
 * CONCAT_NULL_YIELDS_NULL desligados. Sem os SET do framework, todo INSERT numa tabela
 * com índice filtrado (ex.: nickname único WHERE nickname IS NOT NULL) falha.
 *
 * Cada teste cria um banco mucrm_t_dblib_* só dele e apaga no final.
 */
class dblib_session_live_test extends TestCase
{
    private const EXPECTED = [
        'ANSI_NULLS'              => 1,
        'QUOTED_IDENTIFIER'       => 1,
        'ANSI_PADDING'            => 1,
        'ANSI_WARNINGS'           => 1,
        'ARITHABORT'              => 1,
        'CONCAT_NULL_YIELDS_NULL' => 1,
        'NUMERIC_ROUNDABORT'      => 0,
    ];

    private mixed $databaseConfig = null;

    private ?PDO $admin = null;

    private string $database = '';

    /** @var list<string> */
    private array $files = [];

    /** @var array{entries: array<string, mixed>, factories: array<string, callable>} Container antes do teste (o model usa 'db'). */
    private array $containerBefore = ['entries' => [], 'factories' => []];

    protected function setUp(): void
    {
        $dsn = (string) getenv('MUCRM_TEST_DBLIB_DSN');

        if ($dsn === '') {
            $this->markTestSkipped('Defina MUCRM_TEST_DBLIB_DSN para testar o PDO_DBLIB contra um SQL Server real.');
        }

        if (!in_array('dblib', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('A extensão pdo_dblib não está carregada.');
        }

        $this->databaseConfig = config::get('system.database');

        $this->admin = new PDO($dsn, $this->user(), $this->pass(), connection::pdo_options('dblib', 30));
        $this->database = 'mucrm_t_dblib_' . bin2hex(random_bytes(4));
        $this->admin->exec('CREATE DATABASE [' . $this->database . ']');

        // O framework conecta no banco novo pelo bloco dblib, com uma réplica de leitura.
        [$host, $port] = $this->server();
        config::set('system.database.default', 'dblib');
        config::set('system.database.dblib.connection', [
            'host'     => $host,
            'port'     => $port,
            'database' => $this->database,
            'username' => (string) $this->user(),
            'password' => (string) $this->pass(),
            'charset'  => 'UTF-8',
        ]);
        config::set('system.database.dblib.read', ['host' => [$host]]);
        config::set('system.environment', 'local');
        $this->containerBefore = [
            'entries'   => $this->container_property('entries')->getValue(),
            'factories' => $this->container_property('factories')->getValue(),
        ];
        $this->new_request();
    }

    protected function tearDown(): void
    {
        connection::flush();

        if ($this->databaseConfig !== null) {
            $this->container_property('entries')->setValue(null, $this->containerBefore['entries']);
            $this->container_property('factories')->setValue(null, $this->containerBefore['factories']);
        }

        if ($this->databaseConfig !== null) {
            config::set('system.database', $this->databaseConfig);
        }

        foreach ($this->files as $file) {
            is_dir($file) ? $this->remove_dir($file) : @unlink($file);
        }

        if ($this->admin && $this->database !== '') {
            try {
                $this->admin->exec('ALTER DATABASE [' . $this->database . '] SET SINGLE_USER WITH ROLLBACK IMMEDIATE');
            } catch (\Throwable) {
            }

            $this->admin->exec('DROP DATABASE [' . $this->database . ']');
        }

        $this->admin = null;
    }

    public function test_freetds_session_starts_without_the_options_and_rejects_the_insert(): void
    {
        // Prova a causa: o PDO cru do FreeTDS, sem o framework.
        $this->migrate();

        $raw = $this->raw_pdo();
        $options = connection::sqlsrv_session_options($raw);

        if ($options === self::EXPECTED) {
            $this->markTestSkipped('Este FreeTDS já abre a sessão com as opções certas (freetds.conf ajustado).');
        }

        try {
            $raw->exec("INSERT INTO mucrm_forum_members (id, account, role_id, topics_count, posts_count) VALUES (NEWID(), 'cliente-cru', 1, 0, 0)");
            $this->fail('Sem os SET, o SQL Server deveria recusar o INSERT no índice filtrado.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('SET options have incorrect settings', $e->getMessage());
        }
    }

    public function test_write_and_read_connections_get_the_options(): void
    {
        $db = connection::get_instance();
        $reads = (new ReflectionProperty($db, 'reads'))->getValue($db);

        $this->assertCount(1, $reads);

        // A réplica só abre na primeira leitura: aqui abre para conferir a sessão.
        $reads = array_map(static fn ($read) => $read instanceof \Closure ? $read() : $read, $reads);

        foreach ([$db->getPdo(), ...$reads] as $pdo) {
            $this->assertSame(self::EXPECTED, connection::sqlsrv_session_options($pdo));
        }
    }

    public function test_migration_creates_the_filtered_index_with_ansi_nulls(): void
    {
        $this->migrate();

        $table = connection::get_instance()->select(
            "SELECT uses_ansi_nulls FROM sys.tables WHERE name = 'mucrm_forum_members'"
        );
        $index = connection::get_instance()->select(
            "SELECT has_filter, is_unique, filter_definition FROM sys.indexes WHERE name = 'mucrm_forum_members_nickname_unique'"
        );

        $this->assertSame(1, (int) $table[0]->uses_ansi_nulls);
        $this->assertSame(1, (int) $index[0]->has_filter);
        $this->assertSame(1, (int) $index[0]->is_unique);
        $this->assertStringContainsString('IS NOT NULL', (string) $index[0]->filter_definition);
    }

    public function test_member_is_created_automatically_after_a_new_connection(): void
    {
        $this->migrate();

        // Requisição nova (como o /forum): conexões novas, conferidas de novo.
        $this->new_request();

        $first = dblib_forum_member::create(['account' => 'cliente-1', 'role_id' => 1, 'topics_count' => 0, 'posts_count' => 0]);
        $second = dblib_forum_member::create(['account' => 'cliente-2', 'role_id' => 1, 'topics_count' => 0, 'posts_count' => 0]);

        $this->assertNotSame('', (string) $first->id);
        $this->assertNotSame((string) $first->id, (string) $second->id);

        // Reconexão: o PDO novo mantém as opções e o INSERT continua passando.
        $before = connection::get_instance()->getPdo();
        $this->new_request();
        $after = connection::get_instance()->getPdo();

        $this->assertNotSame($before, $after);
        $this->assertSame(self::EXPECTED, connection::sqlsrv_session_options($after));

        dblib_forum_member::create(['account' => 'cliente-3', 'role_id' => 1, 'nickname' => 'Mercado Bom Preço', 'topics_count' => 0, 'posts_count' => 0]);

        // O índice filtrado continua valendo: nick repetido é barrado, NULL não.
        try {
            dblib_forum_member::create(['account' => 'cliente-4', 'role_id' => 1, 'nickname' => 'Mercado Bom Preço', 'topics_count' => 0, 'posts_count' => 0]);
            $this->fail('O índice filtrado deveria barrar o nick repetido.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('mucrm_forum_members_nickname_unique', $e->getMessage());
        }

        $found = dblib_forum_member::query()->where('account', 'cliente-3')->first();

        $this->assertNotNull($found);
        $this->assertSame('Mercado Bom Preço', $found->nickname);
        $this->assertSame(3, (int) connection::get_instance()->select('SELECT COUNT(*) AS total FROM mucrm_forum_members')[0]->total);
    }

    /** Como o começo de uma requisição: descarta as conexões e o 'db' do container usa uma nova. */
    private function new_request(): void
    {
        connection::flush();
        container::set('db', connection::get_instance());
    }

    private function container_property(string $name): ReflectionProperty
    {
        return new ReflectionProperty(container::class, $name);
    }

    /** Roda as duas migrations (tabela + índice filtrado) pelo migrator do framework. */
    private function migrate(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mucrm_dblib_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->files[] = $dir;

        file_put_contents($dir . '/2024_01_01_000001_create_mucrm_forum_members_table.php', <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create('mucrm_forum_members', function (blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('account', 50)->unique();
            $table->unsignedInteger('role_id');
            $table->string('nickname', 50)->nullable();
            $table->unsignedInteger('topics_count')->default(0);
            $table->unsignedInteger('posts_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('mucrm_forum_members');
    }
};
PHP);

        file_put_contents($dir . '/2024_01_01_000002_add_unique_nickname_to_mucrm_forum_members.php', <<<'PHP'
<?php

use MUCRM\engine\database\connection;
use MUCRM\engine\database\migrations\migration;

return new class extends migration
{
    public function up(): void
    {
        connection::get_instance()->statement(
            'CREATE UNIQUE INDEX mucrm_forum_members_nickname_unique ON mucrm_forum_members (nickname) WHERE nickname IS NOT NULL'
        );
    }

    public function down(): void
    {
    }
};
PHP);

        $ran = (new migrator($dir))->run();

        $this->assertCount(2, $ran);
    }

    /** PDO_DBLIB sem o configure_session do framework: a sessão como o FreeTDS entrega. */
    private function raw_pdo(): PDO
    {
        $dsn = (string) preg_replace('/dbname=[^;]+/i', 'dbname=' . $this->database, (string) getenv('MUCRM_TEST_DBLIB_DSN'));

        return new PDO($dsn, $this->user(), $this->pass(), connection::pdo_options('dblib', 30));
    }

    /** @return array{0: string, 1: string} */
    private function server(): array
    {
        if (preg_match('/host=([^;]+)/i', (string) getenv('MUCRM_TEST_DBLIB_DSN'), $match) !== 1) {
            $this->fail('MUCRM_TEST_DBLIB_DSN sem host=.');
        }

        $parts = explode(':', $match[1], 2);

        return [$parts[0], $parts[1] ?? '1433'];
    }

    private function user(): ?string
    {
        return getenv('MUCRM_TEST_DBLIB_USER') ?: null;
    }

    private function pass(): ?string
    {
        return getenv('MUCRM_TEST_DBLIB_PASS') ?: null;
    }

    private function remove_dir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}

/** Modelo no formato do forum_member: UUID e fillable, criado com ::create(). */
class dblib_forum_member extends model
{
    use has_uuids;

    protected string $table = 'mucrm_forum_members';

    protected string $primaryKey = 'id';

    protected $fillable = ['account', 'role_id', 'nickname', 'topics_count', 'posts_count'];
}
