<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container as eloquent_container;
use MUCRM\engine\testing\test_case;
use MUCRM\shared\models\user;
use MUCRM\Tests\auth\roles_test;
use MUCRM\Tests\support\fake_pdo;
use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Papéis no banco numa requisição de verdade: o admin cria o papel por uma tela, e a
 * rota com can:invoice.approve libera na requisição seguinte, sem deploy. A closure do
 * app/permissions.php continua podendo negar.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class roles_feature_test extends test_case
{
    private static string $root = '';

    private fake_pdo $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$root = temp_project::create('mucrm_rolesfeat_', self::project_files());

        temp_project::write(self::$root, 'bootstrap/app.php', <<<'PHP'
<?php

use MUCRM\engine\core\kernel;

kernel::boot(dirname(__DIR__));

return kernel::class;
PHP);

        $loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
        $loader->addPsr4('MUCRM\\', self::$root . '/app/');

        require_once dirname(__DIR__) . '/auth/roles_test.php';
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
        roles_test::create_tables($this->pdo);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, is_admin INTEGER DEFAULT 0, blocked INTEGER DEFAULT 0)');
        $this->pdo->exec("INSERT INTO users (id, name, is_admin, blocked) VALUES (1, 'Admin da empresa', 1, 0), (2, 'Marina Supervisora', 0, 0), (3, 'Carlos Bloqueado', 0, 1)");

        eloquent_container::set('db', connection::swap_for_test($this->pdo));
    }

    public function test_role_created_on_screen_releases_the_route_without_deploy(): void
    {
        $marina = user::query()->find(2);

        $this->acting_as($marina)->post_json('/faturas/10/aprovar')->assert_forbidden();

        // O admin cria o papel e dá para a Marina, pela tela.
        $this->acting_as(user::query()->find(1))
            ->post_json('/admin/papeis', [
                'name'        => 'supervisor-vendas',
                'permissions' => ['invoice.approve', 'customer.*'],
                'user_id'     => 2,
            ])
            ->assert_created();

        $this->acting_as($marina)->post_json('/faturas/10/aprovar')->assert_ok()->assert_json(['aprovada' => 10]);

        $can = $this->acting_as($marina)->get_json('/meus-acessos')->assert_ok()->json('can');
        $this->assertTrue($can['invoice.approve']);
        $this->assertFalse($can['admin.roles']);

        // Tirou a permissão do papel: a próxima requisição já nega.
        $this->acting_as(user::query()->find(1))
            ->put_json('/admin/papeis/supervisor-vendas', ['permissions' => ['customer.*']])
            ->assert_ok();

        $this->acting_as($marina)->post_json('/faturas/10/aprovar')->assert_forbidden();
    }

    public function test_closure_still_denies_a_blocked_user_with_the_role(): void
    {
        $this->acting_as(user::query()->find(1))
            ->post_json('/admin/papeis', ['name' => 'estoque', 'permissions' => ['stock.adjust'], 'user_id' => 3])
            ->assert_created();

        $this->acting_as(user::query()->find(3))->post_json('/estoque/ajustar')->assert_forbidden();

        // O '*' do app/permissions.php nega tudo para bloqueado, antes dos papéis.
        $this->assertTrue(user::query()->find(3)->has_role('estoque'));
    }

    public function test_only_the_admin_closure_manages_roles(): void
    {
        $this->acting_as(user::query()->find(2))
            ->post_json('/admin/papeis', ['name' => 'golpe', 'permissions' => ['*'], 'user_id' => 2])
            ->assert_forbidden();

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM roles')->fetchColumn());
    }

    private static function project_files(): array
    {
        return [
            'config/system.php' => <<<'PHP'
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'url'         => 'http://localhost',
    'app_key'     => 'chave-do-teste-de-papeis-0123456789abcdef',
    'environment' => 'local',
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'array'],
    'database'    => ['default' => 'mysql', 'mysql' => ['connection' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => 'nao_usado', 'username' => 'root', 'password' => '']]],
];
PHP,
            'config/auth.php' => <<<'PHP'
<?php

return ['model' => \MUCRM\shared\models\user::class];
PHP,
            'app/permissions.php' => <<<'PHP'
<?php

return [
    // Bloqueado não pode nada, nem com papel.
    '*'           => fn (object $user) => (int) $user->blocked === 1 ? false : null,
    'admin.roles' => fn (object $user) => (int) $user->is_admin === 1,
];
PHP,
            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\auth\permissions;
use MUCRM\engine\auth\role;
use MUCRM\engine\support\facades\uri;
use MUCRM\shared\models\user;

uri::get('/', fn () => 'Portal')->name('home');

uri::group(['prefix' => 'admin', 'middleware' => ['can:admin.roles']], function () {
    uri::post('/papeis', function () {
        $role = role::create(['name' => request('name')]);
        $role->sync_permissions((array) request('permissions'));
        user::query()->find(request('user_id'))->assign_role($role);

        json(['papel' => $role->name], 201);
    });

    uri::put('/papeis/{name}', function (string $name) {
        role::named($name)->sync_permissions((array) request('permissions'));

        json(['ok' => true]);
    });
});

uri::post('/faturas/{id}/aprovar', fn (string $id) => json(['aprovada' => (int) $id]))->middleware('can:invoice.approve');
uri::post('/estoque/ajustar', fn () => json(['ok' => true]))->middleware('can:stock.adjust');
uri::get('/meus-acessos', fn () => json(['can' => permissions::for_current_user()]));
PHP,
            'app/shared/models/user.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\auth\has_roles;
use MUCRM\engine\eloquent\model;

class user extends model
{
    use has_roles;

    protected string $table = 'users';
    protected bool $timestamps = false;
}
PHP,
            'themes/default/views/errors/403.mucrm.php' => 'sem permissão',
        ];
    }
}
