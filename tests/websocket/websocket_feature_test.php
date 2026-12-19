<?php

namespace MUCRM\Tests\websocket;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container as eloquent_container;
use MUCRM\engine\http\middleware\middleware_registry;
use MUCRM\engine\notification\notifiable;
use MUCRM\engine\notification\notification;
use MUCRM\engine\notification\notifier;
use MUCRM\engine\testing\queue_fake;
use MUCRM\engine\testing\test_case;
use MUCRM\engine\testing\test_response;
use MUCRM\engine\testing\websocket_fake;
use MUCRM\engine\websocket\endpoint;
use MUCRM\engine\websocket\token;
use MUCRM\engine\websocket\websocket;
use MUCRM\shared\models\user;
use MUCRM\shared\notifications\invoice_paid;
use MUCRM\Tests\support\fake_pdo;
use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/websocket_project.php';

/**
 * O lado do site: quem recebe o token (sessão ou token da API), para onde o navegador
 * conecta, o canal das notificações (na hora e pela fila) e o fake dos testes do projeto.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class websocket_feature_test extends test_case
{
    private static string $root = '';

    public static function setUpBeforeClass(): void
    {
        self::$root = temp_project::create('mucrm_wsfeat_', websocket_project::files());

        // Sem o vendor/autoload.php do projeto: aqui o processo já é o do PHPUnit.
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

        // O autoload do framework não conhece o app/ desta pasta temporária.
        require_once self::$root . '/app/shared/models/user.php';
        require_once self::$root . '/app/shared/notifications/invoice_paid.php';
        require_once self::$root . '/app/http/middlewares/authenticate_api.php';
        require_once self::$root . '/app/http/middlewares/ensure_api_allowed.php';
        middleware_registry::register([\MUCRM\http\middlewares\authenticate_api::class, \MUCRM\http\middlewares\ensure_api_allowed::class]);

        cache_manager::use_array_stores(true);
        notifier::flush_for_test();

        $pdo = new fake_pdo('mysql');
        websocket_project::create_tables($pdo);
        eloquent_container::set('db', connection::swap_for_test($pdo));
    }

    private function user(int $id = 15): user
    {
        return user::find($id);
    }

    /** Pedido do navegador, com o conteúdo do token já lido. */
    private function ask(array $headers = []): array
    {
        $answer          = $this->get_json('/_websocket', $headers)->assert_ok()->json();
        $answer['token'] = token::read($answer['token']);

        return $answer;
    }

    // ─── GET /_websocket com a sessão ────────────────────────────────────────

    public function test_signed_in_browser_gets_the_address_and_a_token(): void
    {
        $response = $this->acting_as($this->user())->get_json('/_websocket');

        $response->assert_ok()->assert_header('Cache-Control', 'no-store');
        $this->assertSame(['url', 'token'], array_keys($response->json()));
        $this->assertSame('ws://127.0.0.1:8090/ws', $response->json('url'));

        $token = token::read($response->json('token'));
        $this->assertSame(['users:15'], $token['to']);
        // No máximo uma hora por conexão: depois o login é conferido de novo.
        $this->assertEqualsWithDelta(time() + 3600, $token['until'], 2);
    }

    public function test_connection_does_not_outlive_the_session(): void
    {
        $this->acting_as($this->user());
        $this->with_session(['__last_activity' => time() - 110 * 60, '__started_at' => time() - 3 * 3600]);

        // 120 minutos de limite, 110 parados: sobram 10.
        $this->assertEqualsWithDelta(time() + 600, $this->ask()['token']['until'], 2);

        // Pedir o token não é usar o site: a sessão continua a 10 minutos do fim.
        $this->assertEqualsWithDelta(time() + 600, $this->ask()['token']['until'], 2);
        $this->assertEqualsWithDelta(time() - 110 * 60, $this->session()['__last_activity'], 2);

        // Abrir uma página é.
        $this->get('/painel')->assert_ok();
        $this->assertEqualsWithDelta(time(), $this->session()['__last_activity'], 2);

        // Passou do limite: sem token.
        $this->with_session(['__last_activity' => time() - 121 * 60]);
        $this->get_json('/_websocket')->assert_status(401);
    }

    public function test_nobody_signed_in(): void
    {
        $this->get_json('/_websocket')->assert_status(401)->assert_json(['message' => 'Entre na sua conta para receber notificações.']);
    }

    public function test_two_guards_in_the_same_browser(): void
    {
        $this->acting_as($this->user(15))->acting_as($this->user(16), 'admin');

        $this->assertSame(['users:15', 'users:16'], $this->ask()['token']['to']);
    }

    public function test_changed_password_gets_no_token(): void
    {
        $this->acting_as($this->user());
        connection::get_instance()->exec("UPDATE users SET password = 'outro-hash' WHERE id = 15");
        user::flush_model_cache();

        $this->get_json('/_websocket')->assert_status(401);
    }

    public function test_off_and_wrong_method(): void
    {
        $this->acting_as($this->user())->post_json('/_websocket')->assert_status(405);

        config::set('system.websocket.enabled', false);
        $this->get_json('/_websocket')->assert_status(404);
        $this->get('/_websocket/client.js')->assert_status(404);

        // Um site que ainda não tem o bloco no config.
        config::set('system.websocket', null);
        $this->get_json('/_websocket')->assert_status(404);
    }

    public function test_address_for_the_browser(): void
    {
        $this->acting_as($this->user());

        // Produção: /ws no próprio site, que o Nginx ou o Apache repassa.
        config::set('system.environment', 'production');
        $this->assertSame('ws://127.0.0.1/ws', $this->ask()['url']);

        config::set('system.trusted_proxies', '127.0.0.1');
        $this->assertSame('wss://portal.empresa.com.br/ws', $this->ask([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host'  => 'portal.empresa.com.br',
        ])['url']);

        config::set('system.websocket.url', 'wss://avisos.empresa.com.br/ws');
        $this->assertSame('wss://avisos.empresa.com.br/ws', $this->ask()['url']);
    }

    // ─── GET /_websocket com o token da API ──────────────────────────────────

    public function test_api_token_gets_the_same_answer(): void
    {
        $token = $this->user()->create_token('celular')->plainTextToken;

        $answer = $this->with_token($token)->ask();

        $this->assertSame('ws://127.0.0.1:8090/ws', $answer['url']);
        $this->assertSame(['users:15'], $answer['token']['to']);
        $this->assertEqualsWithDelta(time() + 3600, $answer['token']['until'], 2);
    }

    public function test_connection_does_not_outlive_the_api_token(): void
    {
        $token = $this->user()->create_token('celular', ['*'], new \DateTimeImmutable('+5 minutes'))->plainTextToken;
        $this->assertEqualsWithDelta(time() + 300, $this->with_token($token)->ask()['token']['until'], 2);

        $expired = $this->user()->create_token('antigo', ['*'], new \DateTimeImmutable('-1 minute'))->plainTextToken;
        $this->with_token($expired)->get_json('/_websocket')->assert_status(401);
    }

    public function test_bad_api_token_never_falls_back_to_the_session(): void
    {
        $this->acting_as($this->user(16));

        $this->with_token('mcrm_inventado')->get_json('/_websocket')->assert_status(401);

        // E o token da API ganha da sessão aberta no mesmo navegador.
        $token = $this->user(15)->create_token('celular')->plainTextToken;
        $this->assertSame(['users:15'], $this->with_token($token)->ask()['token']['to']);
    }

    public function test_api_allowlist_applies(): void
    {
        $token = $this->user()->create_token('celular')->plainTextToken;
        config::set('auth.allowed', ['10.0.0.5']);

        $this->with_token($token)->get_json('/_websocket')->assert_status(403);
    }

    public function test_frontend_on_another_domain(): void
    {
        $token = $this->user()->create_token('spa')->plainTextToken;

        // O navegador pergunta antes (preflight), por causa do Authorization.
        $this->call('OPTIONS', '/_websocket', [], [
            'Origin'                         => 'https://app.empresa.com.br',
            'Access-Control-Request-Method'  => 'GET',
            'Access-Control-Request-Headers' => 'authorization',
        ])->assert_status(204)->assert_header('Access-Control-Allow-Origin', 'https://app.empresa.com.br');

        $this->with_token($token)->get_json('/_websocket', ['Origin' => 'https://app.empresa.com.br'])
            ->assert_ok()
            ->assert_header('Access-Control-Allow-Origin', 'https://app.empresa.com.br');

        $this->get_json('/_websocket', ['Origin' => 'https://outro.com'])->assert_header_missing('Access-Control-Allow-Origin');
    }

    // ─── Views em PHP puro ───────────────────────────────────────────────────

    public function test_view_gets_the_client_only_for_whoever_is_signed_in(): void
    {
        $this->get('/painel')->assert_ok()->assert_dont_see('<script', false);

        $html = $this->acting_as($this->user())->get('/painel')->assert_ok()->body;
        $this->assertMatchesRegularExpression('#<script type="module" src="http://127\.0\.0\.1/_websocket/client\.js\?v=[0-9a-f]{8}"></script>#', $html);

        $client = $this->get('/_websocket/client.js')->assert_ok()->assert_header('Content-Type', 'text/javascript; charset=utf-8');
        $this->assertStringContainsString('export function onNotification', $client->body);
        $this->assertStringEndsWith("\nstart(new URL('../_websocket', import.meta.url).href)\n", $client->body);

        config::set('system.websocket.enabled', false);
        $this->get('/painel')->assert_dont_see('<script', false);
    }

    // ─── Envio ───────────────────────────────────────────────────────────────

    public function test_channel_and_fake(): void
    {
        websocket_fake::fake();
        websocket_fake::assert_nothing_sent();

        $this->user()->notify(new invoice_paid(1042));
        websocket::send([$this->user(15), $this->user(16)], 'order.updated', ['id' => 7]);

        $this->assertSame([], notifier::failures());
        websocket_fake::assert_sent_count(2);
        websocket_fake::assert_sent_to($this->user(), callback: fn (array $data): bool => $data['message'] === 'Fatura 1042 paga');
        websocket_fake::assert_sent_to($this->user(16), 'order.updated', fn (array $data): bool => $data === ['id' => 7]);
        $this->assertSame(['to' => ['users:15'], 'event' => 'notification', 'data' => ['message' => 'Fatura 1042 paga', 'url' => '/faturas/1042']], websocket_fake::sent()[0]);

        try {
            websocket_fake::assert_sent_to($this->user(16));
            $this->fail('Bruno não recebeu notificação.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Nenhuma mensagem [notification] do WebSocket para users:16.', $e->getMessage());
        }

        websocket_fake::clear();
        $this->assertFalse(websocket_fake::active());
    }

    public function test_notification_chooses_what_the_page_gets(): void
    {
        websocket_fake::fake();

        $this->user()->notify(new class extends notification {
            public function via(object $notifiable): array
            {
                return ['websocket'];
            }

            public function to_array(object $notifiable): array
            {
                return ['completo' => true];
            }

            public function to_websocket(object $notifiable): ?array
            {
                return ['resumo' => true];
            }
        });

        $this->assertSame(['resumo' => true], websocket_fake::sent()[0]['data']);
    }

    public function test_queue_stores_the_address_and_retries_once(): void
    {
        queue_fake::fake();
        websocket_fake::fake();

        $notification        = new invoice_paid(1042);
        $notification->queue = true;
        $this->user()->notify($notification);

        websocket_fake::assert_nothing_sent();
        queue_fake::assert_pushed_count(1);

        $job = queue_fake::pushed()[0]['job'];
        $this->assertSame(2, $job->tries);
        $this->assertSame([5], $job->backoff);

        // O que o worker faz, em outro processo, só com os dados.
        (new ($job::class)($job->payload()))->handle();
        websocket_fake::assert_sent_to($this->user(), callback: fn (array $data): bool => $data['url'] === '/faturas/1042');
    }

    public function test_server_down_is_a_clear_failure_and_does_not_break_the_site(): void
    {
        config::set('system.websocket.port', self::closed_port());

        // Os outros canais da notificação não são afetados: a falha fica registrada.
        $this->user()->notify(new invoice_paid(1042));
        $this->assertCount(1, notifier::failures());
        $this->assertStringContainsString('php mucrm websocket:serve', notifier::failures()[0]['error']);

        // O logout funciona com o servidor fora.
        $this->acting_as($this->user());
        $this->get('/sair')->assert_ok();
        $this->get_json('/_websocket')->assert_status(401);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('O servidor WebSocket não respondeu em http://127.0.0.1:');
        websocket::send($this->user(), 'order.updated');
    }

    public function test_sending_with_it_off_explains_what_to_do(): void
    {
        config::set('system.websocket.enabled', false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('WEBSOCKET_ENABLED=true');

        websocket::send($this->user(), 'order.updated');
    }

    public function test_message_too_big_or_without_a_name(): void
    {
        websocket_fake::fake();

        foreach (['' => [], 'relatorio' => ['texto' => str_repeat('a', 70000)]] as $event => $data) {
            try {
                websocket::send($this->user(), (string) $event, $data);
                $this->fail('Devia recusar.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('WebSocket', $e->getMessage());
            }
        }

        websocket_fake::assert_nothing_sent();
    }

    public function test_address_of_each_person(): void
    {
        $this->assertSame('users:15', websocket::address($this->user()));

        $plain     = new class { use notifiable; public int $id = 4; };
        $this->assertStringEndsWith(':4', websocket::address($plain));

        $custom = new class {
            public function route_notification_for_websocket(): string
            {
                return 'users:99';
            }
        };
        $this->assertSame('users:99', websocket::address($custom));

        $this->expectException(\RuntimeException::class);
        websocket::address(new user());
    }

    // ─── GET /up ─────────────────────────────────────────────────────────────

    public function test_health_warns_and_does_not_take_the_site_down(): void
    {
        config::set('system.websocket.port', self::closed_port());

        $response = $this->get_json('/up?detail=1', ['Authorization' => 'Bearer token-de-saude'])->assert_ok();
        $this->assertStringContainsString('websocket:serve', json_encode($response->json(), JSON_UNESCAPED_SLASHES));

        config::set('system.websocket.enabled', false);
        $this->assertStringNotContainsString('websocket:serve', $this->get_json('/up?detail=1', ['Authorization' => 'Bearer token-de-saude'])->assert_ok()->body);
    }

    public function test_path_constant_is_reserved(): void
    {
        $this->assertSame('/_websocket', endpoint::PATH);
        $this->assertInstanceOf(test_response::class, $this->get('/_websocket/outra-coisa')->assert_not_found());
    }

    private static function closed_port(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
