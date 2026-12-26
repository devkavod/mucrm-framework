<?php

namespace MUCRM\Tests\notification;

use MUCRM\engine\core\config;
use MUCRM\engine\http\http;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\notification\notifiable;
use MUCRM\engine\notification\notification;
use MUCRM\engine\notification\notifier;
use MUCRM\engine\notification\send_notification_job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\redis_queue;
use MUCRM\engine\queue\worker;
use MUCRM\engine\testing\http_fake;
use MUCRM\Tests\queue\fake_redis;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/queue/failed_jobs_test.php';

/**
 * Webhook de saída: assinado por destino (X-Webhook-Id, X-Timestamp, X-Signature), o
 * destino confere com o segredo, e pela fila tenta de novo com espera crescente.
 */
#[RequiresPhpExtension('redis')]
class webhook_channel_test extends TestCase
{
    private const SECRET = 'segredo-do-erp-do-cliente';

    private mixed $savedKey = null;
    private mixed $savedWebhooks = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->savedKey      = config::get('system.app_key');
        $this->savedWebhooks = config::get('system.webhooks');

        config::set('system.app_key', 'chave-do-teste-de-webhook-0123456789abcdef');
        config::set('system.webhooks', null);

        notifier::flush_for_test();
        http_fake::clear();
    }

    protected function tearDown(): void
    {
        notifier::flush_for_test();
        http_fake::clear();
        queue::set_driver(null);
        config::set('system.app_key', $this->savedKey);
        config::set('system.webhooks', $this->savedWebhooks);

        parent::tearDown();
    }

    /** O que o destino faz com o pedido que chegou: confere com o segredo dele. */
    private function destination_accepts(array $request, string $secret = self::SECRET): bool
    {
        $headers = $request['headers'];

        return webhook_signature::check(
            (string) $request['body'],
            $headers['X-Signature'] ?? null,
            $headers['X-Timestamp'] ?? null,
            $secret
        ) === null;
    }

    public function test_signed_webhook_is_validated_by_the_destination(): void
    {
        http_fake::fake(['*' => ['body' => '{"ok":true}', 'status' => 200]]);

        (new wh_customer(42))->notify(new wh_invoice_paid(1042, self::SECRET));

        $this->assertSame([], notifier::failures());
        http_fake::assert_sent_count(1);

        $request = http_fake::recorded()[0];
        $headers = $request['headers'];

        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://erp.cliente.com.br/webhooks/mucrm', $request['url']);
        $this->assertSame('{"evento":"fatura.paga","fatura":1042,"valor":"1520.30","cliente":"Padaria Pão Quente"}', $request['body']);
        $this->assertSame(['evento' => 'fatura.paga', 'fatura' => 1042, 'valor' => '1520.30', 'cliente' => 'Padaria Pão Quente'], $request['data']);
        $this->assertSame('application/json', $headers['Content-Type']);
        $this->assertSame('MUCRM-Webhook', $headers['User-Agent']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $headers['X-Webhook-Id']);
        $this->assertEqualsWithDelta(time(), (int) $headers['X-Timestamp'], 2);

        // O destino valida com o segredo (e só com ele).
        $this->assertTrue($this->destination_accepts($request));
        $this->assertFalse($this->destination_accepts($request, 'outro-segredo'));

        // E sem o framework: a conta que o manual do integrador mostra.
        $this->assertSame(
            'sha256=' . hash_hmac('sha256', $headers['X-Timestamp'] . '.' . $request['body'], self::SECRET),
            $headers['X-Signature']
        );
        // O id também vai assinado: dois eventos iguais no mesmo segundo não se confundem.
        $this->assertSame(
            'sha256=' . hash_hmac('sha256', 'id:' . $headers['X-Webhook-Id'] . '.' . $headers['X-Timestamp'] . '.' . $request['body'], self::SECRET),
            $headers['X-Webhook-Id-Signature']
        );
    }

    public function test_secret_from_the_notifiable(): void
    {
        http_fake::fake(['*' => ['status' => 204]]);

        (new wh_customer(42, 'segredo-do-cadastro'))->notify(new wh_invoice_paid(7));

        $this->assertTrue($this->destination_accepts(http_fake::recorded()[0], 'segredo-do-cadastro'));
    }

    public function test_without_secret_goes_unsigned_with_event_id(): void
    {
        http_fake::fake(['*' => ['status' => 200]]);

        (new wh_customer(42))->notify(new wh_invoice_paid(7));

        $headers = http_fake::recorded()[0]['headers'];

        $this->assertArrayHasKey('X-Webhook-Id', $headers);
        $this->assertArrayNotHasKey('X-Signature', $headers);
        $this->assertArrayNotHasKey('X-Timestamp', $headers);
    }

    public function test_custom_headers_method_and_id(): void
    {
        http_fake::fake(['*' => ['status' => 200]]);

        $notification          = new wh_invoice_paid(7, self::SECRET);
        $notification->extra   = ['method' => 'PUT', 'headers' => ['X-Tenant' => 'filial-sp', 'X-Lote' => 3], 'id' => 'evt_fatura_7'];

        (new wh_customer(42))->notify($notification);

        $request = http_fake::recorded()[0];

        $this->assertSame('PUT', $request['method']);
        $this->assertSame('filial-sp', $request['headers']['X-Tenant']);
        $this->assertSame('3', $request['headers']['X-Lote']);
        $this->assertSame('evt_fatura_7', $request['headers']['X-Webhook-Id']);
        $this->assertTrue($this->destination_accepts($request));
    }

    public function test_get_signs_the_empty_body_and_sends_query(): void
    {
        http_fake::fake(['*' => ['status' => 200]]);

        $notification        = new wh_invoice_paid(7, self::SECRET);
        $notification->extra = ['method' => 'GET'];

        (new wh_customer(42))->notify($notification);

        $request = http_fake::recorded()[0];

        $this->assertStringContainsString('?evento=fatura.paga&fatura=7', $request['url']);
        $this->assertNull($request['body']);
        $this->assertNull(webhook_signature::check('', $request['headers']['X-Signature'], $request['headers']['X-Timestamp'], self::SECRET));
    }

    public function test_non_2xx_is_a_failure(): void
    {
        http_fake::fake(['*' => ['body' => 'assinatura inválida', 'status' => 401]]);

        (new wh_customer(42))->notify(new wh_invoice_paid(7, self::SECRET));

        $this->assertCount(1, notifier::failures());
        $this->assertStringContainsString('HTTP 401', notifier::failures()[0]['error']);
    }

    public function test_queue_keeps_the_secret_encrypted_and_retries_with_backoff(): void
    {
        $redis = new fake_redis();
        queue::set_driver(new redis_queue('default', $redis));

        $notification        = new wh_invoice_paid(1042, self::SECRET);
        $notification->queue = true;
        $notification->extra = ['tries' => 3, 'backoff' => [60, 600]];

        (new wh_customer(42))->notify($notification);

        // O segredo não fica legível no Redis (nem no banco, no driver database).
        $raw = $redis->lists['mucrm:queue:default'][0];
        $this->assertStringNotContainsString(self::SECRET, $raw);

        $data = json_decode((string) json_decode($raw, true)['payload'], true)['data'];
        $this->assertSame(3, $data['prepared']['tries']);
        $this->assertSame([60, 600], $data['prepared']['backoff']);

        // O job usa as tentativas e as esperas do webhook.
        $job = new send_notification_job($data);
        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 600], $job->backoff);

        // 1ª tentativa: o ERP está fora. Volta para a fila com 60 s de espera.
        http_fake::fake(['*' => [['status' => 503], ['status' => 200]]]);
        (new worker(null, queue::driver()))->run();

        $delayed = $redis->zsets['mucrm:queue:default:delayed'] ?? [];
        $this->assertCount(1, $delayed);
        $this->assertEqualsWithDelta(time() + 60, (int) array_values($delayed)[0], 2);

        // Passou o tempo: a 2ª tentativa entrega, com o mesmo id e hora nova.
        $member = array_key_first($delayed);
        $redis->zsets['mucrm:queue:default:delayed'][$member] = (float) (time() - 1);
        (new worker(null, queue::driver()))->run();

        $sent = http_fake::recorded();
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0]['headers']['X-Webhook-Id'], $sent[1]['headers']['X-Webhook-Id']);
        $this->assertTrue($this->destination_accepts($sent[1]));
        $this->assertSame([], $redis->zsets['mucrm:queue:default:delayed'] ?? []);
        $this->assertSame([], $redis->lists['mucrm:queue:failed'] ?? []);
    }

    public function test_queue_gives_up_after_the_tries(): void
    {
        $redis = new fake_redis();
        queue::set_driver(new redis_queue('default', $redis));

        $notification        = new wh_invoice_paid(1042, self::SECRET);
        $notification->queue = true;
        $notification->extra = ['tries' => 2, 'backoff' => [5]];

        (new wh_customer(42))->notify($notification);

        http_fake::fake(['*' => ['status' => 500]]);

        (new worker(null, queue::driver()))->run();
        $member = array_key_first($redis->zsets['mucrm:queue:default:delayed']);
        $redis->zsets['mucrm:queue:default:delayed'][$member] = (float) (time() - 1);
        (new worker(null, queue::driver()))->run();

        $this->assertCount(2, http_fake::recorded());
        $this->assertCount(1, $redis->lists['mucrm:queue:failed'] ?? []);
        $this->assertStringContainsString('HTTP 500', $redis->lists['mucrm:queue:failed'][0]);
    }

    public function test_default_tries_and_backoff_come_from_config(): void
    {
        $redis = new fake_redis();
        queue::set_driver(new redis_queue('default', $redis));
        config::set('system.webhooks', ['tries' => 8, 'backoff' => [15, 45]]);

        $notification        = new wh_invoice_paid(1, self::SECRET);
        $notification->queue = true;
        (new wh_customer(42))->notify($notification);

        $data = json_decode((string) json_decode($redis->lists['mucrm:queue:default'][0], true)['payload'], true)['data'];

        $this->assertSame(8, $data['prepared']['tries']);
        $this->assertSame([15, 45], $data['prepared']['backoff']);
    }

    public function test_tampered_secret_in_the_queue_fails_instead_of_sending_unsigned(): void
    {
        $channel = notifier::channel('webhook');

        $this->expectException(\RuntimeException::class);
        $channel->deliver(['url' => 'https://erp.cliente.com.br/x', 'payload' => [], 'secret' => base64_encode('{"iv":"x","value":"y","mac":"z"}')]);
    }

    public function test_with_body_sends_exactly_the_given_text(): void
    {
        http_fake::fake(['*' => ['status' => 200]]);

        http::with_body('{"b": 1,  "a": 2}')->post('https://api.exemplo.com/x', ['ignorado' => true]);
        http::with_body('nota=1', 'application/x-www-form-urlencoded')->put('https://api.exemplo.com/y');

        $sent = http_fake::recorded();

        $this->assertSame('{"b": 1,  "a": 2}', $sent[0]['body']);
        $this->assertSame(['b' => 1, 'a' => 2], $sent[0]['data']);
        $this->assertSame('17', $sent[0]['headers']['Content-Length']);
        $this->assertSame('nota=1', $sent[1]['body']);
        $this->assertSame([], $sent[1]['data']);
        $this->assertSame('application/x-www-form-urlencoded', $sent[1]['headers']['Content-Type']);

        // Sem with_body, o corpo gravado é o JSON montado.
        http::post('https://api.exemplo.com/z', ['pedido' => 9]);
        $this->assertSame('{"pedido":9}', http_fake::recorded()[2]['body']);
    }
}

class wh_customer
{
    use notifiable;

    public function __construct(public int $id, private ?string $secret = null)
    {
    }

    public function webhook_secret(): ?string
    {
        return $this->secret;
    }
}

class wh_invoice_paid extends notification
{
    /** @var array<string, mixed> Chaves a mais na mensagem (method, headers, tries...). */
    public array $extra = [];

    public function __construct(private int $invoice, private ?string $secret = null)
    {
    }

    public function via(object $notifiable): array
    {
        return ['webhook'];
    }

    public function to_webhook(object $notifiable): array
    {
        $message = [
            'url'     => 'https://erp.cliente.com.br/webhooks/mucrm',
            'payload' => ['evento' => 'fatura.paga', 'fatura' => $this->invoice, 'valor' => '1520.30', 'cliente' => 'Padaria Pão Quente'],
        ];

        if ($this->secret !== null) {
            $message['secret'] = $this->secret;
        }

        return $this->extra + $message;
    }
}
