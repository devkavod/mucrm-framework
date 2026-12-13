<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\audit\audit;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container as eloquent_container;
use MUCRM\engine\testing\test_case;
use MUCRM\shared\models\customer;
use MUCRM\shared\models\user;
use MUCRM\Tests\support\fake_pdo;
use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Auditoria dentro de uma requisição de verdade (kernel no PHPUnit, pelo test_case):
 * o autor vem da sessão ou do token da API, o IP é o real (proxy confiável) e o
 * request_id é o da requisição.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class audit_feature_test extends test_case
{
    private static string $root = '';

    private fake_pdo $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$root = temp_project::create('mucrm_auditfeat_', self::project_files());

        temp_project::write(self::$root, 'bootstrap/app.php', <<<'PHP'
<?php

use MUCRM\engine\core\kernel;

kernel::boot(dirname(__DIR__));

return kernel::class;
PHP);

        $loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
        $loader->addPsr4('MUCRM\\', self::$root . '/app/');
    }

    public static function tearDownAfterClass(): void
    {
        temp_project::remove(self::$root);
    }

    protected function project_path(): string
    {
        return self::$root;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, password TEXT, created_at TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, credit_limit TEXT, created_at TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE audits (id INTEGER PRIMARY KEY AUTOINCREMENT, auditable_type TEXT, auditable_id TEXT, event TEXT,
            old_values TEXT NULL, new_values TEXT NULL, user_type TEXT NULL, user_id TEXT NULL, ip TEXT NULL, request_id TEXT NULL, created_at TEXT)');
        $this->pdo->exec("INSERT INTO users (id, name, email, password) VALUES (1, 'Marina Gerente', 'marina@empresa.com.br', 'x'), (2, 'Integração ERP', 'erp@empresa.com.br', 'x')");
        $this->pdo->exec("INSERT INTO customers (id, name, credit_limit) VALUES (10, 'Comercial Andrade', '5000.00')");

        eloquent_container::set('db', connection::swap_for_test($this->pdo));
    }

    /** @return array<string, mixed> */
    private function last_audit(): array
    {
        return $this->pdo->query('SELECT * FROM audits ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    public function test_logged_user_ip_and_request_id_go_to_the_trail(): void
    {
        $this->acting_as(user::query()->find(1))
            ->with_header('X-Request-ID', 'req-portal-0001')
            ->put('/clientes/10/limite', ['limite' => '7500.00'])
            ->assert_ok()
            ->assert_json(['limite' => '7500.00']);

        $row = $this->last_audit();
        $this->assertSame('updated', $row['event']);
        $this->assertSame(customer::class, $row['auditable_type']);
        $this->assertSame('10', (string) $row['auditable_id']);
        $this->assertSame(['credit_limit' => '5000.00'], json_decode($row['old_values'], true));
        $this->assertSame(['credit_limit' => '7500.00'], json_decode($row['new_values'], true));
        $this->assertSame(user::class, $row['user_type']);
        $this->assertSame('1', (string) $row['user_id']);
        $this->assertSame('127.0.0.1', $row['ip']);
        $this->assertSame('req-portal-0001', $row['request_id']);

        $customer = customer::query()->find(10);
        $this->assertCount(1, $customer->audits);
        $this->assertSame('Marina Gerente', $customer->audits[0]->user->name);
    }

    public function test_real_ip_behind_a_trusted_proxy(): void
    {
        $this->acting_as(user::query()->find(1))
            ->with_header('X-Forwarded-For', '200.150.10.20')
            ->put('/clientes/10/limite', ['limite' => '8000.00'])
            ->assert_ok();

        $this->assertSame('200.150.10.20', $this->last_audit()['ip'], 'o 127.0.0.1 é proxy confiável no config');
    }

    public function test_api_token_user_is_the_author(): void
    {
        $this->with_token('token-do-erp')
            ->put_json('/api/clientes/10/limite', ['limite' => '9100.00'])
            ->assert_ok();

        $row = $this->last_audit();
        $this->assertSame('2', (string) $row['user_id'], 'usuário do token (request()->set_user)');
        $this->assertNotNull($row['request_id'], 'sem cabeçalho, o kernel gera um');
        $this->assertNotSame('', $row['request_id']);
    }

    public function test_guest_change_has_no_author_and_save_inside_without_auditing_is_skipped(): void
    {
        $this->put('/publico/clientes/10/limite', ['limite' => '100.00'])->assert_ok();

        $row = $this->last_audit();
        $this->assertNull($row['user_id']);
        $this->assertNull($row['user_type']);
        $this->assertSame('127.0.0.1', $row['ip']);

        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM audits')->fetchColumn();
        $this->put('/publico/clientes/10/limite', ['limite' => '200.00', 'silencioso' => '1'])->assert_ok();
        $this->assertSame($before, (int) $this->pdo->query('SELECT COUNT(*) FROM audits')->fetchColumn());
        $this->assertFalse(audit::paused());
    }

    private static function project_files(): array
    {
        return [
            'config/system.php' => <<<'PHP'
<?php

return [
    'theme'           => 'default',
    'stack'           => 'php',
    'url'             => 'http://localhost',
    'app_key'         => 'chave-do-teste-de-auditoria-0123456789abcdef',
    'environment'     => 'local',
    'debug'           => false,
    'timezone'        => 'America/Sao_Paulo',
    'trusted_proxies' => '127.0.0.1',
    'log'             => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'           => ['default' => 'array'],
    'database'        => ['default' => 'mysql', 'mysql' => ['connection' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => 'nao_usado', 'username' => 'root', 'password' => '']]],
];
PHP,
            'config/auth.php' => <<<'PHP'
<?php

return ['model' => \MUCRM\shared\models\user::class];
PHP,
            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\audit\audit;
use MUCRM\engine\support\facades\uri;
use MUCRM\shared\models\customer;

$change = static function (string $id) {
    $customer               = customer::query()->find($id);
    $customer->credit_limit = (string) request('limite');

    request('silencioso') ? audit::without_auditing(fn () => $customer->save()) : $customer->save();

    json(['limite' => $customer->credit_limit]);
};

uri::get('/', fn () => 'Portal')->name('home');
uri::put('/clientes/{id}/limite', $change)->middleware('auth:user');
uri::put('/publico/clientes/{id}/limite', $change);

uri::group(['prefix' => 'api', 'without_csrf' => true, 'middleware' => ['erp.token']], function () use ($change) {
    uri::put('/clientes/{id}/limite', $change);
});
PHP,
            'app/http/middlewares/user_auth.php' => <<<'PHP'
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
PHP,
            'app/http/middlewares/ensure_api_allowed.php' => <<<'PHP'
<?php

namespace MUCRM\http\middlewares;

use MUCRM\engine\http\middleware\ensure_api_allowed as engine_ensure_api_allowed;

class ensure_api_allowed extends engine_ensure_api_allowed
{
    protected string $alias = 'api.allow';
}
PHP,
            'app/http/middlewares/erp_token.php' => <<<'PHP'
<?php

namespace MUCRM\http\middlewares;

use MUCRM\engine\http\middleware\middleware;
use MUCRM\shared\models\user;

class erp_token extends middleware
{
    protected string $alias = 'erp.token';

    public function handle(): bool
    {
        if (request()->bearer_token() !== 'token-do-erp') {
            json(['message' => 'Token inválido'], 401);
        }

        request()->set_user(user::query()->find(2));

        return true;
    }
}
PHP,
            'app/shared/models/user.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\eloquent\model;

class user extends model
{
    protected string $table = 'users';

    protected $hidden = ['password'];
}
PHP,
            'app/shared/models/customer.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\audit\auditable;
use MUCRM\engine\eloquent\model;

class customer extends model
{
    use auditable;

    protected string $table = 'customers';
}
PHP,
            'themes/default/views/errors/500.mucrm.php' => 'erro',
        ];
    }
}
