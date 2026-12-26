<?php

namespace MUCRM\Tests\notification;

use MUCRM\engine\core\config;
use MUCRM\engine\notification\notifiable;
use MUCRM\engine\notification\notification;
use MUCRM\engine\notification\notifier;
use MUCRM\engine\testing\http_fake;
use PHPUnit\Framework\TestCase;

/**
 * Webhook assinado pela rede de verdade (cURL): o destino é um servidor embutido (php -S)
 * com um script PHP puro, sem o framework, como o ERP de um cliente faria seguindo o
 * manual: refaz o HMAC do corpo cru e confere a janela de tempo.
 */
class webhook_server_test extends TestCase
{
    private const SECRET = 'segredo-combinado-com-o-erp';

    private string $root = '';

    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    private mixed $savedKey = null;

    protected function setUp(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            $this->markTestSkipped('proc_open ou cURL indisponível.');
        }

        $this->savedKey = config::get('system.app_key');
        config::set('system.app_key', 'chave-do-teste-de-webhook-servidor-0123456789');
        // O ERP fica na rede da própria empresa.
        config::set('system.webhooks.allow_internal', true);
        notifier::flush_for_test();
        http_fake::clear();

        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/mucrm_whsrv_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/public', 0777, true);

        $secret = self::SECRET;

        // O "ERP": confere a assinatura e grava o que recebeu.
        file_put_contents($this->root . '/public/index.php', <<<PHP
<?php
\$corpo      = file_get_contents('php://input');
\$timestamp  = \$_SERVER['HTTP_X_TIMESTAMP'] ?? '';
\$assinatura = \$_SERVER['HTTP_X_SIGNATURE'] ?? '';
\$esperado   = 'sha256=' . hash_hmac('sha256', \$timestamp . '.' . \$corpo, '{$secret}');
\$valida     = hash_equals(\$esperado, \$assinatura) && abs(time() - (int) \$timestamp) <= 300;

file_put_contents(__DIR__ . '/../recebidos.log', json_encode([
    'metodo'     => \$_SERVER['REQUEST_METHOD'],
    'id'         => \$_SERVER['HTTP_X_WEBHOOK_ID'] ?? null,
    'tipo'       => \$_SERVER['CONTENT_TYPE'] ?? null,
    'agente'     => \$_SERVER['HTTP_USER_AGENT'] ?? null,
    'corpo'      => \$corpo,
    'valida'     => \$valida,
]) . "\\n", FILE_APPEND);

if (is_file(__DIR__ . '/../fora_do_ar')) {
    http_response_code(503);
    exit;
}

http_response_code(\$valida ? 200 : 401);
echo \$valida ? '{"ok":true}' : '{"erro":"assinatura"}';
PHP);

        $socket     = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $null         = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $this->root . '/public'], [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);

        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);

            if ($connection) {
                fclose($connection);

                return;
            }

            usleep(100000);
        }

        $this->fail('O servidor embutido não subiu.');
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }

        foreach (['/public/index.php', '/recebidos.log', '/fora_do_ar'] as $file) {
            @unlink($this->root . $file);
        }

        @rmdir($this->root . '/public');
        @rmdir($this->root);

        notifier::flush_for_test();
        config::set('system.app_key', $this->savedKey);
        config::set('system.webhooks.allow_internal', null);
    }

    /** @return list<array<string, mixed>> */
    private function received(): array
    {
        $lines = is_file($this->root . '/recebidos.log') ? file($this->root . '/recebidos.log', FILE_IGNORE_NEW_LINES) : [];

        return array_map(static fn (string $line): array => json_decode($line, true), $lines ?: []);
    }

    private function url(): string
    {
        return 'http://127.0.0.1:' . $this->port . '/webhooks/mucrm';
    }

    public function test_erp_validates_the_signature_over_the_network(): void
    {
        (new ws_customer($this->url(), self::SECRET))->notify(new ws_order_shipped(5581));

        $this->assertSame([], notifier::failures());

        $received = $this->received();
        $this->assertCount(1, $received);
        $this->assertTrue($received[0]['valida'], 'o ERP conferiu o HMAC do corpo cru');
        $this->assertSame('POST', $received[0]['metodo']);
        $this->assertSame('application/json', $received[0]['tipo']);
        $this->assertSame('MUCRM-Webhook', $received[0]['agente']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $received[0]['id']);
        $this->assertSame('{"evento":"pedido.enviado","pedido":5581,"transportadora":"Correios","rastreio":"BR123456789BR"}', $received[0]['corpo']);
    }

    public function test_internal_address_is_refused_unless_the_app_allows_it(): void
    {
        config::set('system.webhooks.allow_internal', null);

        (new ws_customer($this->url(), self::SECRET))->notify(new ws_order_shipped(5580));

        $this->assertSame([], $this->received(), 'nada chegou ao servidor interno');
        $this->assertCount(1, notifier::failures());
        $this->assertStringContainsString('rede interna', notifier::failures()[0]['error']);
    }

    public function test_wrong_secret_is_refused_by_the_erp_and_becomes_a_failure(): void
    {
        (new ws_customer($this->url(), 'segredo-desatualizado'))->notify(new ws_order_shipped(5582));

        $this->assertFalse($this->received()[0]['valida']);
        $this->assertCount(1, notifier::failures());
        $this->assertStringContainsString('HTTP 401', notifier::failures()[0]['error']);
    }

    public function test_erp_down_is_a_failure_to_retry(): void
    {
        touch($this->root . '/fora_do_ar');

        (new ws_customer($this->url(), self::SECRET))->notify(new ws_order_shipped(5583));

        $this->assertCount(1, notifier::failures());
        $this->assertStringContainsString('HTTP 503', notifier::failures()[0]['error']);
    }
}

class ws_customer
{
    use notifiable;

    public function __construct(private string $url, private string $secret)
    {
    }

    public function route_notification_for_webhook(): string
    {
        return $this->url;
    }

    public function webhook_secret(): string
    {
        return $this->secret;
    }
}

class ws_order_shipped extends notification
{
    public function __construct(private int $order)
    {
    }

    public function via(object $notifiable): array
    {
        return ['webhook'];
    }

    public function to_array(object $notifiable): array
    {
        return ['evento' => 'pedido.enviado', 'pedido' => $this->order, 'transportadora' => 'Correios', 'rastreio' => 'BR123456789BR'];
    }
}
