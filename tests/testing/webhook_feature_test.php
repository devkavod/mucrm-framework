<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container as eloquent_container;
use MUCRM\engine\http\idempotency;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\notification\notifiable;
use MUCRM\engine\notification\notification;
use MUCRM\engine\testing\http_fake;
use MUCRM\engine\testing\test_case;
use MUCRM\engine\testing\test_response;
use MUCRM\Tests\support\fake_pdo;
use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Webhook de entrada numa requisição de verdade: o gateway de pagamento avisa que a
 * fatura foi paga. Só passa assinado, dentro de 5 minutos, e cada evento roda uma vez.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class webhook_feature_test extends test_case
{
    private const SECRET = 'segredo-do-gateway-0123456789';

    private static string $root = '';

    private fake_pdo $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$root = temp_project::create('mucrm_whfeat_', self::project_files());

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

        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec('CREATE TABLE pagamentos_recebidos (id INTEGER PRIMARY KEY AUTOINCREMENT, fatura INTEGER, valor TEXT)');

        eloquent_container::set('db', connection::swap_for_test($this->pdo));
    }

    private function processed(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM pagamentos_recebidos')->fetchColumn();
    }

    /**
     * O gateway envia: corpo JSON, X-Timestamp, X-Signature e (normalmente) X-Webhook-Id.
     *
     * @param array<string, string> $extra
     */
    private function deliver(array $payload, ?int $timestamp = null, ?string $id = 'evt_pagto_1042', string $secret = self::SECRET, array $extra = [], ?string $body = null): test_response
    {
        $body      ??= (string) json_encode($payload);
        $timestamp ??= time();

        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'X-Timestamp'  => (string) $timestamp,
            'X-Signature'  => webhook_signature::sign($body, $secret, $timestamp),
        ];

        if ($id !== null) {
            $headers['X-Webhook-Id'] = $id;
        }

        return $this->without_csrf_token()->call('POST', '/webhooks/pagamentos', [], $extra + $headers, $body);
    }

    private const PAYMENT = ['evento' => 'fatura.paga', 'fatura' => 1042, 'valor' => '1520.30'];

    public function test_signed_webhook_is_processed_once(): void
    {
        $this->deliver(self::PAYMENT)->assert_ok()->assert_exact_json(['recebido' => 1042, 'total' => 1]);

        // O gateway não recebeu a resposta e manda de novo: não paga duas vezes.
        $this->deliver(self::PAYMENT)
            ->assert_ok()
            ->assert_exact_json(['recebido' => 1042, 'total' => 1])
            ->assert_header('Idempotent-Replayed', 'true');

        $this->assertSame(1, $this->processed());

        // Outro evento passa.
        $this->deliver(['evento' => 'fatura.paga', 'fatura' => 1043, 'valor' => '89.90'], id: 'evt_pagto_1043')->assert_ok();
        $this->assertSame(2, $this->processed());
    }

    public function test_more_than_5_minutes_old_is_refused(): void
    {
        $this->deliver(self::PAYMENT, time() - 301)
            ->assert_status(401)
            ->assert_exact_json(['message' => 'Webhook fora da janela de tempo: X-Timestamp antigo ou adiantado.']);

        $this->deliver(self::PAYMENT, time() + 400, 'evt_futuro')->assert_status(401);

        // Dentro da janela, passa.
        $this->deliver(self::PAYMENT, time() - 240)->assert_ok();
        $this->assertSame(1, $this->processed());
    }

    public function test_bad_or_missing_signature_is_refused(): void
    {
        $this->deliver(self::PAYMENT, secret: 'segredo-errado')
            ->assert_status(401)
            ->assert_exact_json(['message' => 'Assinatura do webhook inválida.']);

        // Corpo trocado no caminho (valor maior), com a assinatura do original.
        $original = (string) json_encode(self::PAYMENT);
        $ts       = time();
        $this->without_csrf_token()->call('POST', '/webhooks/pagamentos', [], [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'X-Timestamp'  => (string) $ts,
            'X-Signature'  => webhook_signature::sign($original, self::SECRET, $ts),
            'X-Webhook-Id' => 'evt_adulterado',
        ], str_replace('1520.30', '15200.30', $original))->assert_status(401);

        $this->without_csrf_token()
            ->call('POST', '/webhooks/pagamentos', [], ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $original)
            ->assert_status(401)
            ->assert_exact_json(['message' => 'Webhook sem assinatura (X-Signature e X-Timestamp).']);

        $this->assertSame(0, $this->processed());
    }

    public function test_same_event_id_with_another_body_is_refused(): void
    {
        $this->deliver(self::PAYMENT)->assert_ok();

        $this->deliver(['evento' => 'fatura.paga', 'fatura' => 1042, 'valor' => '1.00'])
            ->assert_status(422)
            ->assert_exact_json(['message' => 'X-Webhook-Id já usada com outro pedido.']);

        $this->assertSame(1, $this->processed());
    }

    public function test_without_event_id_the_same_request_runs_once(): void
    {
        $ts = time();

        $this->deliver(self::PAYMENT, $ts, null)->assert_ok();
        // A mesma requisição copiada e reenviada dentro da janela.
        $this->deliver(self::PAYMENT, $ts, null)->assert_ok()->assert_header('Idempotent-Replayed', 'true');

        $this->assertSame(1, $this->processed());
    }

    public function test_copied_request_does_not_run_again_with_another_id_or_key(): void
    {
        $ts = time();
        $this->deliver(self::PAYMENT, $ts)->assert_ok();

        // Quem copiou a requisição troca o que não é assinado: o id e a Idempotency-Key.
        $this->deliver(self::PAYMENT, $ts, 'evt_inventado')->assert_ok()->assert_header('Idempotent-Replayed', 'true');
        $this->deliver(self::PAYMENT, $ts, null)->assert_ok()->assert_header('Idempotent-Replayed', 'true');
        $this->deliver(self::PAYMENT, $ts, 'evt_outro', extra: ['Idempotency-Key' => 'k1'])->assert_ok()->assert_header('Idempotent-Replayed', 'true');

        $this->assertSame(1, $this->processed());
    }

    public function test_two_events_with_the_same_body_in_the_same_second_run_when_the_id_is_signed(): void
    {
        $ts   = time();
        $body = (string) json_encode(self::PAYMENT);
        $sign = static fn (string $id): array => ['X-Webhook-Id-Signature' => webhook_signature::sign_id($id, $body, self::SECRET, $ts)];

        $this->deliver(self::PAYMENT, $ts, 'evt_1', extra: $sign('evt_1'))->assert_ok()->assert_header_missing('Idempotent-Replayed');
        $this->deliver(self::PAYMENT, $ts, 'evt_2', extra: $sign('evt_2'))->assert_ok()->assert_header_missing('Idempotent-Replayed');
        $this->assertSame(2, $this->processed());

        // Repetição de cada um, id inventado com a assinatura de outro, e id sem assinatura.
        $this->deliver(self::PAYMENT, $ts, 'evt_2', extra: $sign('evt_2'))->assert_header('Idempotent-Replayed', 'true');
        $this->deliver(self::PAYMENT, $ts, 'evt_3', extra: $sign('evt_1'))->assert_header('Idempotent-Replayed', 'true');
        $this->deliver(self::PAYMENT, $ts, 'evt_4')->assert_header('Idempotent-Replayed', 'true');
        $this->assertSame(2, $this->processed());
    }

    public function test_client_key_cannot_take_the_place_of_a_webhook_event(): void
    {
        $this->without_csrf_token()->post_json('/livre', ['x' => 1], ['Idempotency-Key' => 'webhook:pagamentos:id:evt_pagto_1042'])->assert_ok();

        $this->deliver(self::PAYMENT)->assert_ok()->assert_header_missing('Idempotent-Replayed');
        $this->assertSame(1, $this->processed());
    }

    public function test_failure_on_our_side_lets_the_sender_retry(): void
    {
        file_put_contents(self::$root . '/storage/banco_fora', '1');

        try {
            $this->deliver(self::PAYMENT)->assert_status(500);
        } finally {
            unlink(self::$root . '/storage/banco_fora');
        }

        // A nova tentativa do gateway, com o mesmo id, processa (não repete o 500).
        $this->deliver(self::PAYMENT)->assert_ok()->assert_header_missing('Idempotent-Replayed');
        $this->assertSame(1, $this->processed());
    }

    public function test_secret_rotation_accepts_old_and_new(): void
    {
        $this->deliver(self::PAYMENT, id: 'evt_a', secret: 'segredo-antigo-do-gateway')->assert_ok();
        $this->deliver(['evento' => 'fatura.paga', 'fatura' => 7, 'valor' => '1.00'], id: 'evt_b')->assert_ok();
        $this->deliver(['evento' => 'fatura.paga', 'fatura' => 8, 'valor' => '1.00'], id: 'evt_c', secret: 'qualquer')->assert_status(401);

        $this->assertSame(2, $this->processed());
    }

    public function test_route_with_unknown_sender_is_a_configuration_error(): void
    {
        $response = $this->without_csrf_token()->call('POST', '/webhooks/sem-config', [], ['Accept' => 'application/json'], '{}');

        $response->assert_status(500);
        $this->assertStringContainsString('system.webhooks.incoming.erp.secret', $response->exception?->getMessage() ?? '');
    }

    public function test_framework_to_framework(): void
    {
        // A loja manda o webhook (canal webhook do motor) e o ERP, também no MUCRM, recebe.
        http_fake::fake(['*' => ['status' => 200]]);
        (new wf_gateway())->notify(new wf_invoice_paid());

        $sent = http_fake::recorded()[0];

        $this->without_csrf_token()
            ->call('POST', '/webhooks/pagamentos', [], $sent['headers'] + ['Accept' => 'application/json'], $sent['body'])
            ->assert_ok()
            ->assert_exact_json(['recebido' => 2001, 'total' => 1]);

        // A mesma entrega repetida (o worker tentou de novo) não roda outra vez.
        $this->without_csrf_token()
            ->call('POST', '/webhooks/pagamentos', [], $sent['headers'] + ['Accept' => 'application/json'], $sent['body'])
            ->assert_header('Idempotent-Replayed', 'true');

        $this->assertSame(1, $this->processed());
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
    'app_key'     => 'chave-do-teste-de-webhook-0123456789abcdef',
    'environment' => 'local',
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'file'],
    'database'    => ['default' => 'mysql', 'mysql' => ['connection' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => 'nao_usado', 'username' => 'root', 'password' => '']]],
    'webhooks'    => [
        'incoming' => [
            // O novo e o antigo, durante a troca de segredo.
            'pagamentos' => ['secret' => ['segredo-do-gateway-0123456789', 'segredo-antigo-do-gateway'], 'tolerance' => 300],
        ],
    ],
];
PHP,
            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\database\connection;
use MUCRM\engine\support\facades\uri;
use MUCRM\engine\support\request;

uri::post('/webhooks/pagamentos', function () {
    if (is_file(storage_path('banco_fora'))) {
        throw new \RuntimeException('Banco fora do ar');
    }

    $evento = json_decode(request::raw_body(), true);

    $stmt = connection::get_instance()->prepare('INSERT INTO pagamentos_recebidos (fatura, valor) VALUES (?, ?)');
    $stmt->execute([(int) $evento['fatura'], (string) $evento['valor']]);

    $total = (int) connection::get_instance()->query('SELECT COUNT(*) FROM pagamentos_recebidos')->fetchColumn();

    json(['recebido' => (int) $evento['fatura'], 'total' => $total]);
})->without_csrf()->middleware('webhook.signature:pagamentos');

uri::post('/livre', fn () => json(['ok' => true]))->without_csrf();

uri::post('/webhooks/sem-config', fn () => json(['ok' => true]))->without_csrf()->middleware('webhook.signature:erp');
PHP,
            'themes/default/views/errors/500.mucrm.php' => 'erro',
            'themes/default/views/errors/404.mucrm.php' => 'não encontrada',
        ];
    }
}

class wf_gateway
{
    use notifiable;
}

class wf_invoice_paid extends notification
{
    public function via(object $notifiable): array
    {
        return ['webhook'];
    }

    public function to_webhook(object $notifiable): array
    {
        return [
            'url'     => 'https://erp.empresa.com.br/webhooks/pagamentos',
            'payload' => ['evento' => 'fatura.paga', 'fatura' => 2001, 'valor' => '310.00'],
            'secret'  => 'segredo-do-gateway-0123456789',
        ];
    }
}
