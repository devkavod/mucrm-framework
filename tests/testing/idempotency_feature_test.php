<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\http\headers;
use MUCRM\engine\http\idempotency;
use MUCRM\engine\http\middleware\middleware;
use MUCRM\engine\http\status;
use MUCRM\engine\testing\test_case;
use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Idempotency-Key numa requisição de verdade: a resposta guardada só volta para quem fez
 * o pedido, e só depois do login e das outras verificações da rota.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class idempotency_feature_test extends test_case
{
    private static string $root = '';

    public static function setUpBeforeClass(): void
    {
        self::$root = temp_project::create('mucrm_idem_', [
            'config/system.php' => <<<'PHP'
<?php

return [
    'theme' => 'default', 'stack' => 'php', 'url' => 'http://localhost', 'environment' => 'local', 'debug' => false,
    'app_key' => 'chave-do-teste-de-idempotencia-0123456789',
    'timezone' => 'America/Sao_Paulo', 'cache' => ['default' => 'file'],
    'database' => ['default' => 'mysql', 'mysql' => ['connection' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => 'nao_usado', 'username' => 'root', 'password' => '']]],
];
PHP,

            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\http\headers;
use MUCRM\engine\support\facades\uri;

$count = static function (): int {
    $file = storage_path('execucoes');
    file_put_contents($file, 'x', FILE_APPEND);

    return strlen(file_get_contents($file));
};

uri::post('/v1/pay', function () use ($count) {
    headers::set('Set-Cookie: sessao=da-ana');
    headers::set('X-Pedido: 10');
    json(['run' => $count(), 'by' => request()->bearer_token()]);
})->without_csrf()->middleware(\MUCRM\Tests\testing\idem_token_check::class);

uri::post('/v1/pdf', function () use ($count) {
    headers::set('Content-Type: application/pdf');
    $count();
    echo "%PDF\xff\xfe\x00fim";
})->without_csrf();

uri::post('/v1/busy', function () use ($count) {
    json(['run' => $count()], 429);
})->without_csrf();

uri::post('/v1/form', fn () => json(['run' => $count()]))->without_csrf();
PHP,
        ]);

        temp_project::write(self::$root, 'bootstrap/app.php', <<<'PHP'
<?php

use MUCRM\engine\core\kernel;

kernel::boot(dirname(__DIR__));

return kernel::class;
PHP);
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
        cache_manager::use_array_stores(true);
        idempotency::flush_for_test();
        @unlink(self::$root . '/storage/execucoes');
        @unlink(self::$root . '/storage/token_vencido');
        $this->without_csrf_token();
    }

    /** @return array<string, string> */
    private function headers(?string $token, string $key = 'pedido-10'): array
    {
        return ['Idempotency-Key' => $key] + ($token === null ? [] : ['Authorization' => 'Bearer ' . $token]);
    }

    public function test_same_person_gets_the_stored_response_without_the_cookie(): void
    {
        $this->post_json('/v1/pay', ['total' => 10], $this->headers('ana'))->assert_exact_json(['run' => 1, 'by' => 'ana']);

        $again = $this->post_json('/v1/pay', ['total' => 10], $this->headers('ana'))
            ->assert_ok()
            ->assert_exact_json(['run' => 1, 'by' => 'ana'])
            ->assert_header('Idempotent-Replayed', 'true')
            ->assert_header('X-Pedido', '10');

        // O cookie da primeira resposta não volta (o XSRF-TOKEN é o desta visita).
        $this->assertStringNotContainsString('da-ana', (string) json_encode([$again->headers, $again->cookies]));
    }

    public function test_nobody_else_receives_the_stored_response(): void
    {
        $this->post_json('/v1/pay', ['total' => 10], $this->headers('ana'))->assert_ok();

        // Sem login: 401, e não a resposta da Ana.
        $this->post_json('/v1/pay', ['total' => 10], $this->headers(null))->assert_status(401);

        // Outra pessoa com a mesma chave faz o pedido dela.
        $this->post_json('/v1/pay', ['total' => 10], $this->headers('bia'))->assert_exact_json(['run' => 2, 'by' => 'bia']);
    }

    public function test_refused_login_is_not_kept_for_the_next_attempt(): void
    {
        file_put_contents(self::$root . '/storage/token_vencido', '1');
        $this->post_json('/v1/pay', ['total' => 10], $this->headers('ana'))->assert_status(401);

        unlink(self::$root . '/storage/token_vencido');
        $this->post_json('/v1/pay', ['total' => 10], $this->headers('ana'))->assert_ok();
    }

    public function test_too_many_requests_is_not_kept(): void
    {
        $this->post_json('/v1/busy', [], $this->headers(null))->assert_status(429)->assert_exact_json(['run' => 1]);
        $this->post_json('/v1/busy', [], $this->headers(null))->assert_status(429)->assert_exact_json(['run' => 2]);
    }

    public function test_binary_response_is_repeated_byte_by_byte(): void
    {
        $this->post_json('/v1/pdf', [], $this->headers(null))->assert_ok();
        $again = $this->post_json('/v1/pdf', [], $this->headers(null))->assert_header('Idempotent-Replayed', 'true');

        $this->assertSame("%PDF\xff\xfe\x00fim", $again->body);
    }

    public function test_form_with_other_fields_and_the_same_key_is_refused(): void
    {
        // Formulário multipart: o PHP deixa o corpo cru vazio.
        $this->call('POST', '/v1/form', ['valor' => '10'], $this->headers(null), '')->assert_ok();
        $this->call('POST', '/v1/form', ['valor' => '99999'], $this->headers(null), '')->assert_status(422);
    }
}

class idem_token_check extends middleware
{
    protected string $alias = 'idem.token';

    public function handle(): bool
    {
        if (in_array(request()->bearer_token(), ['ana', 'bia'], true) && !is_file(storage_path('token_vencido'))) {
            return true;
        }

        status::send(401);
        headers::set('Content-Type: application/json');
        echo '{"message":"login"}';

        return false;
    }
}
