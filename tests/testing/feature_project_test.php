<?php

namespace MUCRM\Tests\testing;

use MUCRM\Tests\support\temp_project;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Os testes de um projeto de verdade, rodados pelo PHPUnit dele em outro processo: o
 * phpunit.xml do skeleton, .env, .env.testing, factories, migrations e testing\test_case.
 *
 * O critério do item 16: um teste cria dez clientes por factory, chama GET /clientes
 * logado e confere o JSON, e o banco volta vazio no teste seguinte (MySQL em
 * MUCRM_TEST_MYSQL_DSN, num banco criado e apagado aqui).
 */
class feature_project_test extends TestCase
{
    private string $root = '';

    private string $database = '';

    private ?PDO $admin = null;

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open indisponível.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->admin !== null && $this->database !== '') {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->database . '`');
        }

        temp_project::remove($this->root);
    }

    public function test_project_tests_without_database_run_with_the_skeleton_phpunit_xml(): void
    {
        $this->project(['tests/feature/home_test.php' => self::HOME_TEST, 'tests/unit/cnpj_test.php' => self::UNIT_TEST]);

        [$code, $out, $err] = temp_project::phpunit($this->root);

        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('OK (5 tests', $out);
    }

    public function test_make_test_creates_a_feature_test_that_passes(): void
    {
        $this->project();

        [$code, $out] = temp_project::cli($this->root, ['make:test', 'pagina_inicial']);
        $this->assertSame(0, $code, $out);

        [$code, $out, $err] = temp_project::phpunit($this->root);

        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('OK (1 test', $out);
    }

    public function test_refresh_database_refuses_without_a_test_database(): void
    {
        // Sem .env.testing: o teste para antes de conectar (o banco do .env nem existe).
        $this->project(['tests/feature/customers_test.php' => self::CUSTOMERS_TEST], envTesting: null);

        [$code, $out, $err] = temp_project::phpunit($this->root);

        $this->assertSame(1, $code, $out . $err);
        $this->assertStringContainsString('Sem banco de teste: crie o .env.testing com DB_DATABASE=', $out);
        $this->assertStringNotContainsString('Erro ao conectar', $out);
    }

    public function test_refresh_database_refuses_the_development_database(): void
    {
        $this->project(['tests/feature/customers_test.php' => self::CUSTOMERS_TEST], envTesting: "DB_DATABASE=loja_dev\n", devDatabase: 'loja_dev');

        [$code, $out, $err] = temp_project::phpunit($this->root);

        $this->assertSame(1, $code, $out . $err);
        $this->assertStringContainsString('O .env.testing aponta para o mesmo banco do .env (loja_dev)', $out);
    }

    public function test_refresh_database_requires_app_env_testing(): void
    {
        $this->project(['tests/feature/customers_test.php' => self::CUSTOMERS_TEST], phpunitEnv: false);

        [$code, $out, $err] = temp_project::phpunit($this->root);

        $this->assertSame(1, $code, $out . $err);
        $this->assertStringContainsString('Os testes de banco rodam com APP_ENV=testing', $out);
    }

    public function test_ten_customers_by_factory_json_and_empty_database_in_the_next_test(): void
    {
        $dsn = (string) getenv('MUCRM_TEST_MYSQL_DSN');

        if ($dsn === '') {
            $this->markTestSkipped('Precisa de MUCRM_TEST_MYSQL_DSN.');
        }

        $this->admin    = new PDO($dsn, getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->database = 'mucrm_t_feat_' . bin2hex(random_bytes(4));
        $this->admin->exec('CREATE DATABASE `' . $this->database . '`');

        // Tabela de outro sistema no mesmo banco: o migrate:fresh do MUCRM só apaga as
        // tabelas que as migrations criaram.
        $this->admin->exec('CREATE TABLE `' . $this->database . '`.`erp_legado` (id INT)');

        $devDatabase = 'mucrm_t_dev_' . bin2hex(random_bytes(4));

        $this->project(
            ['tests/feature/customers_test.php' => self::CUSTOMERS_TEST, 'tests/unit/cnpj_test.php' => self::UNIT_TEST],
            envTesting: 'DB_DATABASE=' . $this->database . "\n",
            devDatabase: $devDatabase,
        );

        [$code, $out, $err] = temp_project::phpunit($this->root, ['--testdox']);

        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('OK (7 tests', $out);
        $this->assertStringContainsString('Ten customers listed as json', $out);
        $this->assertStringContainsString('Database is empty again', $out);

        // De novo, no banco já migrado: o migrate:fresh refaz as tabelas e tudo passa.
        [$code, $out, $err] = temp_project::phpunit($this->root);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('OK (7 tests', $out);

        // Migrado e vazio: tudo que os testes gravaram foi desfeito.
        $db     = new PDO(preg_replace('/dbname=[^;]+/', 'dbname=' . $this->database, $dsn), getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        $this->assertContains('customers', $tables);
        $this->assertContains('users', $tables);
        $this->assertContains('erp_legado', $tables, 'tabela de outro sistema fica');
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM customers')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn());

        // O banco do .env (desenvolvimento) nunca foi tocado.
        $this->assertSame([], $this->admin->query("SHOW DATABASES LIKE '{$devDatabase}'")->fetchAll());
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, string> $tests
     */
    private function project(array $tests = [], ?string $envTesting = "DB_DATABASE=loja_test\n", string $devDatabase = 'loja', bool $phpunitEnv = true): void
    {
        $dsn = (string) getenv('MUCRM_TEST_MYSQL_DSN');
        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=(\d+)/', $dsn, $port);

        $env = implode("\n", [
            'APP_KEY=chave-do-teste-de-projeto-0123456789abcdef',
            'APP_ENV=local',
            'APP_URL=http://127.0.0.1',
            'DB_HOST=' . ($host[1] ?? '127.0.0.1'),
            'DB_PORT=' . ($port[1] ?? '3306'),
            'DB_DATABASE=' . $devDatabase,
            'DB_USERNAME=' . (getenv('MUCRM_TEST_MYSQL_USER') ?: 'root'),
            'DB_PASSWORD=' . (getenv('MUCRM_TEST_MYSQL_PASS') ?: ''),
        ]) . "\n";

        $files = [
            '.env'              => $env,
            'phpunit.xml'       => $phpunitEnv ? self::PHPUNIT_XML : str_replace('<env name="APP_ENV" value="testing" force="true"/>', '', self::PHPUNIT_XML),
            'config/system.php' => self::SYSTEM_CONFIG,
            'config/auth.php'   => "<?php\n\nreturn ['model' => \\MUCRM\\shared\\models\\user::class];\n",
            'routes/web.php'    => self::ROUTES,
            'app/http/middlewares/user_auth.php' => self::USER_AUTH,
            'app/shared/models/user.php'         => self::USER_MODEL,
            'app/shared/models/customer.php'     => self::CUSTOMER_MODEL,
            'database/factories/user_factory.php'     => self::USER_FACTORY,
            'database/factories/customer_factory.php' => self::CUSTOMER_FACTORY,
            'database/migrations/2024_01_01_000001_create_users_table.php'     => self::USERS_MIGRATION,
            'database/migrations/2024_01_01_000002_create_customers_table.php' => self::CUSTOMERS_MIGRATION,
            'themes/default/home.mucrm.php' => "<h1>Distribuidora Aliança</h1>\n",
            // Como no skeleton: as duas pastas do phpunit.xml existem.
            'tests/unit/.gitkeep'    => '',
            'tests/feature/.gitkeep' => '',
        ];

        if ($envTesting !== null) {
            $files['.env.testing'] = $envTesting;
        }

        $this->root = temp_project::create('mucrm_featproj_', $files + $tests);
    }

    private const PHPUNIT_XML = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php"
         colors="true"
         cacheDirectory=".phpunit.cache"
         failOnWarning="true"
         failOnRisky="true">
    <testsuites>
        <testsuite name="unit">
            <directory suffix="_test.php">tests/unit</directory>
        </testsuite>
        <testsuite name="feature">
            <directory suffix="_test.php">tests/feature</directory>
        </testsuite>
    </testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="CACHE_DRIVER" value="array" force="true"/>
        <env name="MAIL_DRIVER" value="array" force="true"/>
        <env name="LOG_REPORT_TO" value="" force="true"/>
    </php>
</phpunit>
XML;

    private const SYSTEM_CONFIG = <<<'PHP'
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'url'         => env('APP_URL', ''),
    'app_key'     => env('APP_KEY', ''),
    'environment' => env('APP_ENV', 'production'),
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line', 'report_to' => env('LOG_REPORT_TO', '')],
    'cache'       => ['default' => env('CACHE_DRIVER', 'file')],
    'mail'        => ['driver' => env('MAIL_DRIVER', 'smtp')],
    'database'    => [
        'default' => 'mysql',
        'mysql'   => [
            'connection' => [
                'driver'   => 'mysql',
                'host'     => env('DB_HOST', '127.0.0.1'),
                'port'     => env('DB_PORT', '3306'),
                'database' => env('DB_DATABASE', 'mucrm'),
                'username' => env('DB_USERNAME', 'root'),
                'password' => env('DB_PASSWORD', ''),
            ],
        ],
    ],
];
PHP;

    private const ROUTES = <<<'PHP'
<?php

use MUCRM\engine\support\facades\uri;
use MUCRM\shared\models\customer;

uri::get('/', fn () => \MUCRM\engine\template\view::render('home'))->name('home');

uri::post('/contato', function () {
    request()->validate(['email' => 'required|email', 'mensagem' => 'required|min:10']);
    res()->success('Recebemos sua mensagem.')->to('home');
})->name('contact');

uri::get('/clientes', function () {
    $customers = customer::query()->order_by('id')->get();

    json(['total' => count($customers), 'data' => json_decode(json_encode($customers), true)]);
})->middleware('auth:user')->name('customers.index');

uri::post('/clientes', function () {
    $data = request()->validate(['name' => 'required', 'cnpj' => 'required|cnpj', 'email' => 'required|email']);
    customer::create($data);
    res()->success('Cliente cadastrado.')->to('customers.index');
})->middleware('auth:user')->name('customers.store');
PHP;

    private const USER_AUTH = <<<'PHP'
<?php

namespace MUCRM\http\middlewares;

use MUCRM\engine\http\middleware\middleware;
use MUCRM\engine\support\auth\auth;

class user_auth extends middleware
{
    protected string $alias = 'auth:user';

    public function handle(): bool
    {
        if (!auth::check('user')) {
            res()->to('home');

            return false;
        }

        return true;
    }
}
PHP;

    private const USER_MODEL = <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\eloquent\model;

class user extends model
{
    protected string $table = 'users';

    protected $fillable = ['name', 'email'];

    protected $hidden = ['password'];
}
PHP;

    private const CUSTOMER_MODEL = <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\eloquent\model;

class customer extends model
{
    protected string $table = 'customers';

    protected $fillable = ['name', 'cnpj', 'email'];
}
PHP;

    private const USER_FACTORY = <<<'PHP'
<?php

namespace MUCRM\database\factories;

use MUCRM\engine\database\factories\factory;
use MUCRM\shared\models\user;

class user_factory extends factory
{
    protected string $model = user::class;

    public function definition(): array
    {
        return [
            'name'     => $this->fake->name(),
            'email'    => $this->fake->email(),
            'password' => password_hash('senha-forte-123', PASSWORD_DEFAULT),
        ];
    }
}
PHP;

    private const CUSTOMER_FACTORY = <<<'PHP'
<?php

namespace MUCRM\database\factories;

use MUCRM\engine\database\factories\factory;
use MUCRM\shared\models\customer;

class customer_factory extends factory
{
    protected string $model = customer::class;

    public function definition(): array
    {
        return [
            'name'  => $this->fake->company(),
            'cnpj'  => $this->fake->cnpj(),
            'email' => $this->fake->email(),
        ];
    }
}
PHP;

    private const USERS_MIGRATION = <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create('users', function (blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('users');
    }
};
PHP;

    private const CUSTOMERS_MIGRATION = <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create('customers', function (blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('cnpj', 18);
            $table->string('email');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('customers');
    }
};
PHP;

    private const HOME_TEST = <<<'PHP'
<?php

namespace MUCRM\tests\feature;

use MUCRM\engine\testing\test_case;

class home_test extends test_case
{
    public function test_home_page(): void
    {
        $this->get('/')->assert_ok()->assert_see('Distribuidora Aliança');
    }

    public function test_contact_form_validates_and_thanks(): void
    {
        $this->from('/')
            ->post('/contato', ['email' => 'x', 'mensagem' => 'oi'])
            ->assert_redirect('/')
            ->assert_validation_error('email')
            ->assert_validation_error('mensagem');

        $this->post('/contato', ['email' => 'compras@padariasol.example.com', 'mensagem' => 'Quero uma proposta para 200 caixas.'])
            ->assert_redirect('/')
            ->assert_valid()
            ->assert_session_has('__flash_message.message', 'Recebemos sua mensagem.');
    }

    public function test_guest_cannot_see_customers(): void
    {
        $this->get_json('/clientes')->assert_redirect('/');
    }
}
PHP;

    private const UNIT_TEST = <<<'PHP'
<?php

namespace MUCRM\tests\unit;

use MUCRM\engine\database\factories\fake;
use MUCRM\engine\support\validation\brazil;
use PHPUnit\Framework\TestCase;

class cnpj_test extends TestCase
{
    public function test_fake_cnpj_is_valid(): void
    {
        $this->assertTrue(brazil::is_cnpj((new fake())->cnpj()));
    }

    public function test_masked_cnpj_is_rejected_with_wrong_digits(): void
    {
        $this->assertFalse(brazil::is_cnpj('11.222.333/0001-82'));
    }
}
PHP;

    private const CUSTOMERS_TEST = <<<'PHP'
<?php

namespace MUCRM\tests\feature;

use MUCRM\engine\testing\refresh_database;
use MUCRM\engine\testing\test_case;
use MUCRM\shared\models\customer;
use MUCRM\shared\models\user;

class customers_test extends test_case
{
    use refresh_database;

    public function test_ten_customers_listed_as_json(): void
    {
        customer::factory()->count(10)->create();

        $this->acting_as(user::factory()->create())
            ->get_json('/clientes')
            ->assert_ok()
            ->assert_json(['total' => 10])
            ->assert_json_count(10, 'data');

        $this->assert_database_count('customers', 10);
    }

    public function test_database_is_empty_again(): void
    {
        $this->assert_database_count('customers', 0);
        $this->assert_database_count('users', 0);
    }

    public function test_store_validates_and_saves(): void
    {
        $this->acting_as(user::factory()->create())
            ->from('/clientes')
            ->post('/clientes', ['name' => '', 'cnpj' => '123', 'email' => 'x'])
            ->assert_validation_error('name')
            ->assert_validation_error('cnpj');

        $this->post('/clientes', ['name' => 'Padaria Sol', 'cnpj' => '11.222.333/0001-81', 'email' => 'compras@padariasol.example.com'])
            ->assert_redirect('/clientes')
            ->assert_session_has('__flash_message.type', 'success');

        $this->assert_database_has('customers', ['name' => 'Padaria Sol', 'cnpj' => '11.222.333/0001-81']);
        $this->assert_database_count('customers', 1);
    }

    public function test_store_did_not_leak_into_this_test(): void
    {
        $this->assert_database_missing('customers', ['name' => 'Padaria Sol']);
    }

    public function test_transaction_inside_the_app_still_runs_after_commit(): void
    {
        $sent = false;

        \MUCRM\engine\database\connection::get_instance()->transaction(function () use (&$sent) {
            customer::factory()->create();

            \MUCRM\engine\database\connection::after_commit(function () use (&$sent) {
                $sent = true;
            });
        });

        $this->assertTrue($sent);
        $this->assert_database_count('customers', 1);
    }
}
PHP;
}
