<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

/**
 * Conexões nomeadas: dois bancos no mesmo request, cada um com driver, gramática,
 * transação e after_commit próprios.
 */
class named_connections_test extends TestCase
{
    private array $database = [];

    protected function setUp(): void
    {
        $this->database = (array) (config::get('system.database') ?? []);
        connection::flush();
    }

    protected function tearDown(): void
    {
        config::set('system.database', $this->database);
        connection::flush();
        container::set('db', null);
    }

    // ─── Resolução da configuração ──────────────────────────────────────────

    public function test_canonical_name(): void
    {
        config::set('system.database.default', 'mysql');

        $this->assertSame('default', connection::canonical_name(null));
        $this->assertSame('default', connection::canonical_name(''));
        $this->assertSame('default', connection::canonical_name('default'));
        $this->assertSame('default', connection::canonical_name('mysql'), 'O nome da padrão é a padrão.');
        $this->assertSame('erp', connection::canonical_name('erp'));
    }

    public function test_settings_of_a_named_connection(): void
    {
        config::set('system.database.default', 'mysql');
        config::set('system.database.query_timeout_seconds', 30);
        config::set('system.database.lock_timeout_ms', 8000);
        config::set('system.database.connections', [
            'erp' => [
                'driver'   => 'sqlsrv',
                'host'     => '10.0.0.9',
                'port'     => '1433',
                'database' => 'ERP',
                'username' => 'site',
                'password' => 'segredo',
                'read'     => ['host' => ['10.0.0.10', '10.0.0.11']],
                'lock_timeout_ms'       => 3000,
                'query_timeout_seconds' => 120,
            ],
        ]);

        $settings = connection::settings('erp');

        $this->assertSame('sqlsrv', $settings['driver']);
        $this->assertSame(['host' => '10.0.0.9', 'port' => '1433', 'database' => 'ERP', 'username' => 'site', 'password' => 'segredo'], $settings['write']);
        $this->assertSame(['10.0.0.10', '10.0.0.11'], array_column($settings['reads'], 'host'));
        $this->assertSame('ERP', $settings['reads'][0]['database'], 'A réplica herda o resto do primário.');
        $this->assertSame(3000, $settings['lock_timeout_ms']);
        $this->assertSame(120, $settings['query_timeout']);
    }

    public function test_named_connection_inherits_global_timeouts(): void
    {
        config::set('system.database.query_timeout_seconds', 45);
        config::set('system.database.lock_timeout_ms', 2500);
        config::set('system.database.connections', ['relatorios' => ['driver' => 'pgsql', 'host' => 'bi']]);

        $settings = connection::settings('relatorios');

        $this->assertSame(45, $settings['query_timeout']);
        $this->assertSame(2500, $settings['lock_timeout_ms']);
        $this->assertSame([], $settings['reads']);
    }

    public function test_driver_block_works_as_a_connection_name(): void
    {
        config::set('system.database.default', 'mysql');
        config::set('system.database.connections', []);
        config::set('system.database.sqlsrv', [
            'connection' => ['host' => 'mssql', 'port' => '1433', 'database' => 'Legado', 'username' => 'sa', 'password' => 'x'],
            'read'       => [['host' => 'mssql-ro']],
        ]);

        $settings = connection::settings('sqlsrv');

        $this->assertSame('sqlsrv', $settings['driver']);
        $this->assertSame('Legado', $settings['write']['database']);
        $this->assertSame(['mssql-ro'], array_column($settings['reads'], 'host'));
    }

    public function test_default_may_point_to_a_named_connection(): void
    {
        config::set('system.database.default', 'principal');
        config::set('system.database.connections', [
            'principal' => ['driver' => 'pgsql', 'host' => 'db', 'database' => 'loja'],
        ]);

        $settings = connection::settings('default');

        $this->assertSame('pgsql', $settings['driver']);
        $this->assertSame('loja', $settings['write']['database']);
    }

    public function test_unknown_connection_and_driver_are_refused(): void
    {
        config::set('system.database.connections', ['ruim' => ['driver' => 'oracle']]);

        try {
            connection::settings('nao_existe');
            $this->fail('Aceitou conexão sem configuração.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('nao_existe', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('oracle');
        connection::settings('ruim');
    }

    public function test_dblib_options_come_from_the_named_connection(): void
    {
        config::set('system.database.connections', [
            'legado' => ['driver' => 'dblib', 'host' => 'velho', 'port' => '1433', 'database' => 'DB', 'charset' => '', 'version' => '7.3'],
        ]);

        $settings = connection::settings('legado');
        $this->assertSame(['charset' => '', 'version' => '7.3'], $settings['dblib']);

        $this->assertSame('dblib:host=velho:1433;dbname=DB;version=7.3', connection::dblib_dsn('velho', '1433', 'DB', $settings['dblib']));
        $this->assertSame('dblib:host=velho:1433;dbname=DB;charset=UTF-8', connection::dblib_dsn('velho', '1433', 'DB', []));
    }

    // ─── Duas conexões no mesmo processo ────────────────────────────────────

    public function test_each_connection_keeps_its_own_proxy_and_grammar(): void
    {
        [$default, $erp] = $this->two_connections();

        $this->assertSame($erp, connection::get_instance('erp'));
        $this->assertSame($erp, $default->connection('erp'), 'DB::connection(\'erp\') pela facade.');
        $this->assertSame($default, connection::get_instance());
        $this->assertSame($default, $erp->connection(), 'Sem nome, volta para a padrão.');
        $this->assertSame('erp', $erp->connection_name());
        $this->assertSame('pgsql', $erp->driver_name());

        $this->assertSame('SELECT * FROM `customers` WHERE `id` = ?', $default->table('customers')->where('id', 1)->to_sql());
        $this->assertSame('SELECT * FROM "TB_CLIENTES" WHERE "id" = ?', $erp->table('TB_CLIENTES')->where('id', 1)->to_sql());
    }

    public function test_queries_go_to_the_right_database(): void
    {
        [$default, $erp] = $this->two_connections();

        $default->statement('INSERT INTO customers (name) VALUES (?)', ['Site']);
        $erp->statement('INSERT INTO "TB_CLIENTES" (name) VALUES (?)', ['ERP']);

        $this->assertSame(['Site'], array_column($default->select('SELECT name FROM customers'), 'name'));
        $this->assertSame(['ERP'], array_column($erp->select('SELECT name FROM "TB_CLIENTES"'), 'name'));
    }

    public function test_transactions_are_independent(): void
    {
        [$default, $erp] = $this->two_connections();

        $erp->beginTransaction();
        $this->assertSame(1, $erp->transaction_level());
        $this->assertSame(0, $default->transaction_level(), 'A transação do ERP não abre a do site.');

        $default->transaction(function () use ($default) {
            $default->statement('INSERT INTO customers (name) VALUES (?)', ['Site']);
        });

        $erp->statement('INSERT INTO "TB_CLIENTES" (name) VALUES (?)', ['ERP']);
        $erp->rollBack();

        $this->assertCount(1, $default->select('SELECT * FROM customers'), 'O commit do site valeu.');
        $this->assertCount(0, $erp->select('SELECT * FROM "TB_CLIENTES"'), 'O rollback do ERP valeu só lá.');
    }

    public function test_after_commit_is_scoped_by_connection(): void
    {
        [$default, $erp] = $this->two_connections();
        $ran = [];

        $erp->transaction(function () use (&$ran, $erp) {
            // Agendado na padrão (sem transação): roda na hora.
            connection::after_commit(function () use (&$ran) { $ran[] = 'site'; });

            // Agendado no ERP: espera o commit de lá.
            connection::after_commit(function () use (&$ran) { $ran[] = 'erp'; }, 'erp');

            $this->assertSame(['site'], $ran);
        });

        $this->assertSame(['site', 'erp'], $ran);

        // Commit da padrão não dispara o que está esperando o ERP.
        $erp->beginTransaction();
        connection::after_commit(function () use (&$ran) { $ran[] = 'erp 2'; }, 'erp');
        $default->transaction(fn () => null);
        $this->assertSame(['site', 'erp'], $ran);
        $erp->commit();
        $this->assertSame(['site', 'erp', 'erp 2'], $ran);
    }

    public function test_model_uses_its_named_connection(): void
    {
        [$default, $erp] = $this->two_connections();
        container::set('db', $default);

        (new site_customer(['name' => 'Maria']))->save();
        (new erp_customer(['name' => 'Acme']))->save();

        $this->assertSame(['Maria'], site_customer::query()->get()->pluck('name'));
        $this->assertSame(['Acme'], erp_customer::query()->get()->pluck('name'));
        $this->assertSame('erp', (new erp_customer())->get_connection_name());
        $this->assertNull((new site_customer())->get_connection_name());
    }

    /** @return array{0: object, 1: object} Padrão (MySQL fingido) e ERP (PostgreSQL fingido). */
    private function two_connections(): array
    {
        config::set('system.database.default', 'mysql');

        $site = new fake_pdo('mysql');
        $site->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');

        $erp = new fake_pdo('pgsql');
        $erp->exec('CREATE TABLE "TB_CLIENTES" (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');

        return [connection::swap_for_test($site), connection::swap_for_test($erp, [], 'erp')];
    }
}

class site_customer extends model
{
    protected string $table = 'customers';
    protected bool $timestamps = false;
    protected $fillable = ['name'];
}

class erp_customer extends model
{
    protected ?string $connection = 'erp';
    protected string $table = 'TB_CLIENTES';
    protected bool $timestamps = false;
    protected $fillable = ['name'];
}
