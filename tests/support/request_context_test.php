<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\core\kernel;
use MUCRM\engine\http\http;
use MUCRM\engine\queue\queue;
use MUCRM\engine\support\log_writer;
use MUCRM\engine\support\request_context;
use MUCRM\engine\testing\http_fake;
use PHPUnit\Framework\TestCase;

/**
 * Contexto da requisição: ID no log, na fila e no cURL.
 */
class request_context_test extends TestCase
{
    private string $root = '';

    private string $previous_base = '';

    protected function setUp(): void
    {
        request_context::end();
        http_fake::clear();
        unset($_SERVER['HTTP_X_REQUEST_ID'], $_SERVER['HTTP_X_CORRELATION_ID']);

        $prop = new \ReflectionProperty(kernel::class, 'base_path');
        $this->previous_base = (string) $prop->getValue();
    }

    protected function tearDown(): void
    {
        request_context::end();
        http_fake::clear();

        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, $this->previous_base);

        if ($this->root !== '' && is_dir($this->root)) {
            $log = $this->root . '/storage/logs/ctx_test.log';
            if (is_file($log)) {
                @unlink($log);
            }
            @rmdir($this->root . '/storage/logs');
            @rmdir($this->root . '/storage');
            @rmdir($this->root);
        }
    }

    public function test_start_gera_id_e_helper_le(): void
    {
        request_context::start();

        $id = request_context::id();
        $this->assertNotNull($id);
        $this->assertSame(32, strlen($id));
        $this->assertSame($id, request_id());
        $this->assertTrue(request_context::active());

        request_context::end();
        $this->assertNull(request_id());
        $this->assertFalse(request_context::active());
    }

    public function test_reaproveita_cabecalho_de_entrada(): void
    {
        $_SERVER['HTTP_X_REQUEST_ID'] = 'req-do-proxy-01';

        request_context::start();

        $this->assertSame('req-do-proxy-01', request_context::id());
    }

    public function test_log_inclui_request_id_sozinho(): void
    {
        $this->root = sys_get_temp_dir() . '/mucrm_ctx_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/storage/logs', 0775, true);

        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, $this->root);

        request_context::start('abc123deadbeef00abc123deadbeef00');

        $writer = new log_writer('ctx_test');
        $writer->info('pedido criado', ['order' => 9]);

        $line = (string) file_get_contents($this->root . '/storage/logs/ctx_test.log');

        $this->assertStringContainsString('pedido criado', $line);
        $this->assertStringContainsString('"order":9', $line);
        $this->assertStringContainsString('"request_id":"abc123deadbeef00abc123deadbeef00"', $line);

        request_context::end();
        @unlink($this->root . '/storage/logs/ctx_test.log');
        $writer->info('fora do ciclo');
        $after = (string) file_get_contents($this->root . '/storage/logs/ctx_test.log');
        $this->assertStringNotContainsString('request_id', $after);
    }

    public function test_http_envia_x_request_id(): void
    {
        http_fake::fake(['*' => ['body' => '{}', 'status' => 200]]);
        request_context::start('id-http-001');

        http::get('https://api.exemplo.com/ping');

        $this->assertSame('id-http-001', http_fake::recorded()[0]['headers']['X-Request-ID'] ?? null);
    }

    public function test_http_nao_sobrescreve_cabecalho_ja_definido(): void
    {
        http_fake::fake(['*' => ['body' => '{}', 'status' => 200]]);
        request_context::start('id-interno');

        http::with_headers(['X-Request-ID' => 'id-manual'])->get('https://api.exemplo.com/ping');

        $this->assertSame('id-manual', http_fake::recorded()[0]['headers']['X-Request-ID'] ?? null);
    }

    public function test_sign_payload_com_e_sem_request_id(): void
    {
        if (!config('system.app_key')) {
            \MUCRM\engine\core\config::set('system.app_key', 'test-key-for-hmac-context');
        }

        $base = [
            'job'        => 'MUCRM\\shared\\jobs\\demo',
            'data'       => ['a' => 1],
            'created_at' => 1700000000,
        ];

        $mac_old = queue::sign_payload($base);

        $with = $base;
        $with['request_id'] = 'rid-1';
        $mac_new = queue::sign_payload($with);

        $this->assertNotSame($mac_old, $mac_new);
        $this->assertSame($mac_old, queue::sign_payload($base));
    }

    public function test_set_e_get_no_bag(): void
    {
        request_context::start('x');
        request_context::set('user_id', 42);

        $this->assertSame(42, request_context::get('user_id'));
        $this->assertSame(['request_id' => 'x', 'user_id' => 42], request_context::all());
    }
}
