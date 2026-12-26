<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\core\container;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container as eloquent_container;
use MUCRM\engine\testing\test_case;
use MUCRM\shared\models\customer;
use MUCRM\shared\models\user;
use MUCRM\Tests\support\fake_pdo;
use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * testing\test_case de verdade: um projeto (rotas, handlers, middlewares, views e models)
 * chamado pelo kernel dentro do PHPUnit, sem servidor. Cada teste roda num processo
 * próprio, porque o kernel sobe uma vez por processo.
 *
 * O banco é o SQLite em memória (fake_pdo) atrás de um connection_proxy de verdade:
 * transação do teste, savepoints e after_commit são os do motor.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class feature_test_case_test extends test_case
{
    private static string $root = '';

    private fake_pdo $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$root = temp_project::create('mucrm_feature_', self::project_files());

        // O bootstrap do projeto temporário inclui o vendor dele; aqui o autoload já é o do framework.
        temp_project::write(self::$root, 'bootstrap/app.php', <<<'PHP'
<?php

use MUCRM\engine\core\kernel;

kernel::boot(dirname(__DIR__));
kernel::middleware([\MUCRM\http\middlewares\share_company::class]);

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
        $this->pdo->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, cnpj TEXT, email TEXT, active INTEGER DEFAULT 1, created_at TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, number TEXT, total TEXT, status TEXT, created_at TEXT NULL, updated_at TEXT NULL)');

        $proxy = connection::swap_for_test($this->pdo);
        eloquent_container::set('db', $proxy);

        if (class_exists(container::class) && method_exists(container::class, 'set')) {
            container::set('db', $proxy);
        }
    }

    // ─── Páginas, status e corpo ─────────────────────────────────────────────

    public function test_get_runs_the_route_through_the_kernel(): void
    {
        $this->get('/')
            ->assert_ok()
            ->assert_see('Portal do cliente')
            ->assert_header('Content-Type')
            ->assert_header('X-Content-Type-Options', 'nosniff');

        $this->get('/nao-existe')->assert_not_found();
    }

    public function test_folder_of_system_url_is_part_of_the_request(): void
    {
        // system.url = http://localhost/loja: o caminho do teste é o da rota.
        $this->get('/onde-estou')->assert_ok()->assert_json([
            'uri'    => '/loja/onde-estou',
            'script' => '/loja/index.php',
            'host'   => 'localhost',
            'query'  => ['pagina' => null],
        ]);

        $this->get('/onde-estou?pagina=2')->assert_json(['query' => ['pagina' => '2']]);
        $this->get('/onde-estou', [])->assert_json(['method' => 'GET']);
    }

    public function test_flag_service_is_ready_before_the_flag_helper(): void
    {
        $this->get('/')->assert_ok();

        app('flag')->define('checkout_v2', true);
        $this->assertTrue(flag('checkout_v2'));
    }

    public function test_title_of_the_previous_page_is_forgotten(): void
    {
        \MUCRM\engine\support\facades\uri::get('/contato', static fn () => title('Contato'));

        $response = $this->with_session(['__page_title' => 'Painel'])->get('/contato');

        $response->assert_ok()->assert_see('Contato')->assert_dont_see('Painel');
    }

    public function test_wrong_login_keeps_what_was_typed_except_the_password(): void
    {
        \MUCRM\engine\support\facades\uri::post('/entrar', static fn () => res()->with_input('password', 'Senha errada.')->back());
        \MUCRM\engine\support\facades\uri::get('/entrar', static fn () => 'e-mail=' . old('email') . ' senha=' . old('password', 'vazia'));

        $this->from('/entrar')->post('/entrar', ['email' => 'ana@empresa.com.br', 'password' => 'segredo'])->assert_redirect('/loja/entrar');

        $this->get('/entrar')->assert_ok()->assert_see('e-mail=ana@empresa.com.br senha=vazia');
    }

    public function test_view_escapes_and_shows_values(): void
    {
        $user = user::factory()->create(['name' => 'Ana <Financeiro>']);

        $this->acting_as($user)
            ->get('/painel')
            ->assert_ok()
            ->assert_see('Olá, Ana <Financeiro>')
            ->assert_dont_see('<Financeiro>', false);
    }

    public function test_abort_and_error_pages_keep_the_status(): void
    {
        $this->get('/faturas/999')->assert_not_found();

        $response = $this->get('/erro');
        $response->assert_status(500);
        $this->assertInstanceOf(\RuntimeException::class, $response->exception);
        $this->assertSame('Falha ao falar com o ERP', $response->exception->getMessage());
    }

    public function test_record_that_does_not_exist_is_404(): void
    {
        $user = user::factory()->create();

        $response = $this->acting_as($user)->put('/clientes/999', ['name' => 'Ninguém']);
        $response->assert_not_found()->assert_header('Content-Type', 'text/html; charset=UTF-8');
        $this->assertInstanceOf(\MUCRM\engine\eloquent\model_not_found_exception::class, $response->exception);

        $this->acting_as($user)
            ->put('/clientes/999', ['name' => 'Ninguém'], ['Accept' => 'application/json'])
            ->assert_not_found()
            ->assert_exact_json(['message' => 'Página não encontrada']);
    }

    public function test_head_has_status_and_no_body(): void
    {
        $this->assertSame('', $this->call('HEAD', '/')->assert_ok()->body);
    }

    public function test_without_exception_handling_throws_the_error(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Falha ao falar com o ERP');

        $this->without_exception_handling()->get('/erro');
    }

    // ─── Login, sessão e CSRF ────────────────────────────────────────────────

    public function test_guest_is_redirected_and_acting_as_enters(): void
    {
        $this->get('/painel')->assert_redirect('/loja/');

        $user = user::factory()->create(['name' => 'Bruno Lima']);

        $this->acting_as($user)->get('/painel')->assert_ok()->assert_see('Olá, Bruno Lima');
        $this->assertSame((string) $user->id, (string) $this->session()['user_id']);
    }

    public function test_session_survives_between_requests_of_the_same_test(): void
    {
        $this->post('/carrinho', ['produto' => 'caneta'])->assert_redirect('/loja/carrinho');
        $this->post('/carrinho', ['produto' => 'caderno'])->assert_redirect();

        $this->get('/carrinho')->assert_json(['itens' => ['caneta', 'caderno']]);
        $this->assertSame(['caneta', 'caderno'], $this->session()['carrinho']);
    }

    public function test_csrf_token_goes_with_forms_and_its_absence_is_419(): void
    {
        $this->post('/carrinho', ['produto' => 'caneta'])->assert_redirect();

        $this->without_csrf_token()
            ->post('/carrinho', ['produto' => 'caderno'])
            ->assert_status(419);

        // Sem token, nada foi gravado.
        $this->assertSame(['caneta'], $this->session()['carrinho']);
    }

    public function test_xsrf_cookie_is_sent_and_kept(): void
    {
        $response = $this->get('/');

        $response->assert_cookie('XSRF-TOKEN', (string) $this->session()['_token']);
    }

    public function test_with_session_and_flash_messages(): void
    {
        $this->with_session(['filial' => 'Campinas'])
            ->get('/filial')
            ->assert_json(['filial' => 'Campinas']);

        $this->post('/avisos', [])->assert_session_has('__flash_message.message', 'Aviso enviado aos clientes.');
    }

    // ─── Validação ───────────────────────────────────────────────────────────

    public function test_form_validation_redirects_back_with_errors_and_old_input(): void
    {
        $user = user::factory()->create();

        $response = $this->acting_as($user)
            ->from('/clientes/novo')
            ->post('/clientes', ['name' => '', 'cnpj' => '11.111.111/1111-11', 'email' => 'x']);

        $response->assert_redirect('/loja/clientes/novo')
            ->assert_validation_error('name')
            ->assert_validation_error('cnpj')
            ->assert_validation_error('email')
            ->assert_session_has('__old_post.cnpj', '11.111.111/1111-11');

        $this->assert_database_count('customers', 0);
    }

    public function test_api_validation_is_422_json(): void
    {
        $this->with_token('token-do-erp')
            ->post_json('/api/pedidos', ['customer_id' => 'abc'])
            ->assert_unprocessable()
            ->assert_validation_error('customer_id')
            ->assert_validation_error('total')
            ->assert_json_path('message', 'The given data was invalid.');
    }

    public function test_valid_form_saves_and_redirects(): void
    {
        $user = user::factory()->create();

        $this->acting_as($user)
            ->post('/clientes', ['name' => 'Padaria Sol', 'cnpj' => '11.222.333/0001-81', 'email' => 'compras@padariasol.example.com'])
            ->assert_redirect('/loja/clientes')
            ->assert_valid()
            ->assert_session_has('__flash_message.type', 'success');

        $this->assert_database_has('customers', ['name' => 'Padaria Sol', 'cnpj' => '11.222.333/0001-81']);
        $this->assert_database_missing('customers', ['name' => 'Mercado Central']);
    }

    // ─── JSON, API e verbos ──────────────────────────────────────────────────

    public function test_ten_customers_by_factory_listed_as_json_when_logged_in(): void
    {
        customer::factory()->count(10)->create();
        $user = user::factory()->create();

        $this->get_json('/clientes')->assert_redirect();

        $response = $this->acting_as($user)->get_json('/clientes');

        $response->assert_ok()
            ->assert_header('Content-Type', 'application/json; charset=utf-8')
            ->assert_json(['total' => 10])
            ->assert_json_count(10, 'data')
            ->assert_json_path('data.0.cnpj', fn (string $cnpj) => \MUCRM\engine\support\validation\brazil::is_cnpj($cnpj));
    }

    public function test_put_and_delete_forms_use_method_spoofing(): void
    {
        $user     = user::factory()->create();
        $customer = customer::factory()->create(['name' => 'Ótica Ideal']);

        $this->acting_as($user)
            ->put('/clientes/' . $customer->id, ['name' => 'Ótica Ideal Matriz'])
            ->assert_redirect('/loja/clientes');
        $this->assert_database_has('customers', ['id' => $customer->id, 'name' => 'Ótica Ideal Matriz']);

        $this->delete('/clientes/' . $customer->id)->assert_redirect();
        $this->assert_database_missing('customers', ['id' => $customer->id]);
    }

    public function test_json_verbs_send_the_real_method_and_body(): void
    {
        $this->with_token('token-do-erp');

        $this->put_json('/api/eco', ['pedido' => 7, 'itens' => ['a', 'b']])
            ->assert_ok()
            ->assert_exact_json(['method' => 'PUT', 'data' => ['pedido' => 7, 'itens' => ['a', 'b']]]);

        $this->patch_json('/api/eco', ['status' => 'pago'])->assert_json(['method' => 'PATCH', 'data.status' => 'pago']);
        $this->delete_json('/api/eco')->assert_json(['method' => 'DELETE']);
    }

    public function test_with_token_reaches_the_api_middleware(): void
    {
        $this->get_json('/api/pedidos')->assert_status(401)->assert_json(['message' => 'Token inválido']);

        invoice_rows($this->pdo);

        $this->with_token('token-do-erp')
            ->get_json('/api/pedidos')
            ->assert_ok()
            ->assert_json_count(2)
            ->assert_json(['0.number' => 'NF-1001', '1.total' => '99.90']);
    }

    public function test_created_status_and_after_commit_inside_the_test_transaction(): void
    {
        connection::get_instance()->begin_test_transaction();

        $customer = customer::factory()->create();

        $this->with_token('token-do-erp')
            ->post_json('/api/pedidos', ['customer_id' => $customer->id, 'total' => '150.00'])
            ->assert_created()
            ->assert_json(['number' => 'NF-0001', 'after_commit' => true]);

        $this->assert_database_has('invoices', ['number' => 'NF-0001', 'status' => 'emitida']);

        connection::get_instance()->rollback_test_transaction();

        $this->assert_database_count('invoices', 0);
        $this->assert_database_count('customers', 0);
    }

    // ─── Inertia ─────────────────────────────────────────────────────────────

    public function test_inertia_visit_returns_the_page(): void
    {
        customer::factory()->count(3)->create();

        $this->get_inertia('/inertia/clientes')
            ->assert_ok()
            ->assert_header('X-Inertia', 'true')
            ->assert_inertia('customers/Index', [
                'customers' => fn (array $list) => count($list) === 3,
                'company'   => 'Distribuidora Aliança',
            ])
            ->assert_inertia_missing('customers.0.password');
    }

    // ─── Asserts que falham ──────────────────────────────────────────────────

    public function test_failed_status_assert_explains_the_app_error(): void
    {
        $response = $this->get('/erro');

        try {
            $response->assert_ok();
            $this->fail('assert_ok deveria falhar');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Esperava o status 200 e veio 500', $e->getMessage());
            $this->assertStringContainsString('Erro no app: RuntimeException: Falha ao falar com o ERP', $e->getMessage());
        }

        try {
            $this->get('/')->assert_redirect();
            $this->fail('assert_redirect deveria falhar');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Esperava um redirect e veio o status 200', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------

    /** @return array<string, string> */
    private static function project_files(): array
    {
        return [
            'config/system.php' => <<<'PHP'
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'url'         => 'http://localhost/loja',
    'app_key'     => 'chave-do-teste-de-feature-0123456789abcdef',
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
            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\support\facades\uri;
use MUCRM\http\web\handlers\customer_handler;

uri::get('/', fn () => '<h1>Portal do cliente</h1>')->name('home');
uri::get('/clientes/novo', fn () => 'Novo cliente')->name('customers.create');

uri::get('/onde-estou', fn () => json([
    'uri'    => $_SERVER['REQUEST_URI'],
    'script' => $_SERVER['SCRIPT_NAME'],
    'host'   => $_SERVER['SERVER_NAME'],
    'method' => $_SERVER['REQUEST_METHOD'],
    'query'  => ['pagina' => request('pagina')],
]));

uri::get('/painel', [customer_handler::class, 'panel'])->middleware('auth:user');
uri::get('/faturas/{id}', fn () => abort(404));
uri::get('/erro', function () {
    throw new \RuntimeException('Falha ao falar com o ERP');
});

uri::get('/carrinho', fn () => json(['itens' => $_SESSION['carrinho'] ?? []]))->name('cart');
uri::post('/carrinho', function () {
    $_SESSION['carrinho'][] = request('produto');
    res()->to('cart');
});
uri::get('/filial', fn () => json(['filial' => $_SESSION['filial'] ?? null]));
uri::post('/avisos', function () {
    res()->success('Aviso enviado aos clientes.')->back();
});

uri::get('/clientes', [customer_handler::class, 'index'])->middleware('auth:user')->name('customers.index');
uri::post('/clientes', [customer_handler::class, 'store'])->middleware('auth:user');
uri::put('/clientes/{id}', [customer_handler::class, 'update'])->middleware('auth:user');
uri::delete('/clientes/{id}', [customer_handler::class, 'destroy'])->middleware('auth:user');

uri::get('/inertia/clientes', fn () => inertia('customers/Index', [
    'customers' => \MUCRM\shared\models\customer::query()->get(),
]));

uri::group(['prefix' => 'api', 'without_csrf' => true, 'middleware' => ['erp.token']], function () {
    uri::get('/pedidos', fn () => json(\MUCRM\engine\eloquent\container::get('db')->query('SELECT number, total FROM invoices ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC)));
    uri::post('/pedidos', function () {
        $data = request()->validate(['customer_id' => 'required|integer', 'total' => 'required|numeric']);
        $db   = \MUCRM\engine\eloquent\container::get('db');
        $sent = false;

        $db->transaction(function () use ($db, $data, &$sent) {
            $db->prepare('INSERT INTO invoices (customer_id, number, total, status) VALUES (?, ?, ?, ?)')
                ->execute([$data['customer_id'], 'NF-0001', $data['total'], 'emitida']);

            \MUCRM\engine\database\connection::after_commit(function () use (&$sent) {
                $sent = true;
            });
        });

        json(['number' => 'NF-0001', 'after_commit' => $sent], 201);
    });
    uri::put('/eco', fn () => json(['method' => $_SERVER['REQUEST_METHOD'], 'data' => request()->all()]));
    uri::patch('/eco', fn () => json(['method' => $_SERVER['REQUEST_METHOD'], 'data' => request()->all()]));
    uri::delete('/eco', fn () => json(['method' => $_SERVER['REQUEST_METHOD']]));
});
PHP,
            'app/http/web/handlers/customer_handler.php' => <<<'PHP'
<?php

namespace MUCRM\http\web\handlers;

use MUCRM\engine\support\auth\auth;
use MUCRM\engine\template\view;
use MUCRM\shared\models\customer;

class customer_handler
{
    public function panel(): string
    {
        return view::render('painel', ['name' => auth::user('user')->name]);
    }

    public function index(): void
    {
        $customers = customer::query()->get();

        json(['total' => count($customers), 'data' => json_decode(json_encode($customers), true)]);
    }

    public function store(): void
    {
        $data = request()->validate([
            'name'  => 'required',
            'cnpj'  => 'required|cnpj',
            'email' => 'required|email',
        ]);

        customer::create($data);

        res()->success('Cliente cadastrado.')->to('customers.index');
    }

    public function update(string $id): void
    {
        $customer = customer::find_or_fail($id);
        $customer->force_fill(['name' => request('name')])->save();

        res()->to('customers.index');
    }

    public function destroy(string $id): void
    {
        customer::find_or_fail($id)->delete();

        res()->to('customers.index');
    }
}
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

class erp_token extends middleware
{
    protected string $alias = 'erp.token';

    public function handle(): bool
    {
        if (request()->bearer_token() !== 'token-do-erp') {
            json(['message' => 'Token inválido'], 401);
        }

        return true;
    }
}
PHP,
            'app/http/middlewares/share_company.php' => <<<'PHP'
<?php

namespace MUCRM\http\middlewares;

use MUCRM\engine\http\middleware\middleware;

class share_company extends middleware
{
    public function handle(): bool
    {
        inertia()->share('company', 'Distribuidora Aliança');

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

    protected $fillable = ['name', 'email'];

    protected $hidden = ['password'];
}
PHP,
            'app/shared/models/customer.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\eloquent\model;

class customer extends model
{
    protected string $table = 'customers';

    protected $fillable = ['name', 'cnpj', 'email'];
}
PHP,
            'database/factories/user_factory.php' => <<<'PHP'
<?php

namespace MUCRM\database\factories;

use MUCRM\engine\database\factories\factory;
use MUCRM\shared\models\user;

class user_factory extends factory
{
    protected string $model = user::class;

    public function definition(): array
    {
        $name = $this->fake->name();

        return [
            'name'     => $name,
            'email'    => $this->fake->email($name),
            'password' => password_hash('senha-forte-123', PASSWORD_DEFAULT),
        ];
    }
}
PHP,
            'database/factories/customer_factory.php' => <<<'PHP'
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
            'name'   => $this->fake->company(),
            'cnpj'   => $this->fake->cnpj(),
            'email'  => $this->fake->email(),
            'active' => 1,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['active' => 0]);
    }
}
PHP,
            'themes/default/painel.mucrm.php' => <<<'PHP'
<h1>Olá, <?= e($name) ?></h1>
PHP,
        ];
    }
}

/** Duas notas no banco, sem model. */
function invoice_rows(\PDO $pdo): void
{
    $pdo->exec("INSERT INTO invoices (customer_id, number, total, status) VALUES (1, 'NF-1001', '1250.00', 'paga'), (1, 'NF-1002', '99.90', 'aberta')");
}
