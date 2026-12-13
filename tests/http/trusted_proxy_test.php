<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\core\config;
use MUCRM\engine\http\trusted_proxy;
use MUCRM\engine\support\request;
use MUCRM\engine\support\url_manager;
use PHPUnit\Framework\TestCase;

/**
 * Proxy confiável: IP real, HTTPS e host atrás de balanceador e Cloudflare.
 */
class trusted_proxy_test extends TestCase
{
    private array $server = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        config::set('system.trusted_proxies', null);
        config::set('system.domain', null);
        url_manager::reset_cache();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        config::set('system.trusted_proxies', null);
        config::set('system.domain', null);
        url_manager::reset_cache();
    }

    // ─── Sem proxy configurado: cabeçalhos ignorados ────────────────────────

    public function test_without_config_forwarded_headers_are_ignored(): void
    {
        $server = [
            'REMOTE_ADDR'            => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR'   => '6.6.6.6',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST'  => 'falso.com',
            'HTTP_HOST'              => 'loja.com.br',
        ];

        $this->assertSame('10.0.0.1', trusted_proxy::client_ip($server));
        $this->assertFalse(trusted_proxy::is_secure($server));
        $this->assertSame('loja.com.br', trusted_proxy::host($server));
        $this->assertFalse(trusted_proxy::from_trusted_proxy($server));
    }

    public function test_missing_or_invalid_remote_addr_falls_back_to_localhost(): void
    {
        $this->assertSame('127.0.0.1', trusted_proxy::client_ip([]));
        $this->assertSame('127.0.0.1', trusted_proxy::client_ip(['REMOTE_ADDR' => 'lixo']));
    }

    // ─── IP real ────────────────────────────────────────────────────────────

    public function test_client_ip_from_trusted_proxy(): void
    {
        config::set('system.trusted_proxies', ['10.0.0.1']);

        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '200.150.10.20'];
        $this->assertSame('200.150.10.20', trusted_proxy::client_ip($server));
    }

    public function test_client_ip_ignores_value_spoofed_on_the_left(): void
    {
        config::set('system.trusted_proxies', ['10.0.0.1']);

        // O cliente mandou "6.6.6.6"; o balanceador acrescentou o IP real à direita.
        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 200.150.10.20'];
        $this->assertSame('200.150.10.20', trusted_proxy::client_ip($server));
    }

    public function test_client_ip_skips_chain_of_trusted_proxies(): void
    {
        config::set('system.trusted_proxies', ['10.0.0.0/8']);

        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '200.150.10.20, 10.1.2.3, 10.9.9.9'];
        $this->assertSame('200.150.10.20', trusted_proxy::client_ip($server));

        // Só proxies na cadeia: o mais à esquerda é o palpite.
        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.1.2.3, 10.9.9.9'];
        $this->assertSame('10.1.2.3', trusted_proxy::client_ip($server));

        // Sem X-Forwarded-For: o próprio proxy.
        $this->assertSame('10.0.0.1', trusted_proxy::client_ip(['REMOTE_ADDR' => '10.0.0.1']));
    }

    public function test_client_ip_stops_at_invalid_value(): void
    {
        config::set('system.trusted_proxies', ['10.0.0.1']);

        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '200.150.10.20, lixo'];
        $this->assertSame('10.0.0.1', trusted_proxy::client_ip($server), 'Não confia no que vem antes do lixo.');

        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'lixo, 200.150.10.20'];
        $this->assertSame('200.150.10.20', trusted_proxy::client_ip($server));
    }

    public function test_client_ip_strips_ports_and_brackets(): void
    {
        config::set('system.trusted_proxies', '*');

        $this->assertSame('200.150.10.20', trusted_proxy::client_ip(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '200.150.10.20:5555']));
        $this->assertSame('2001:db8::1', trusted_proxy::client_ip(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '[2001:db8::1]:443']));
    }

    public function test_request_ip_uses_trusted_proxy(): void
    {
        config::set('system.trusted_proxies', ['10.0.0.1']);
        $_SERVER['REMOTE_ADDR']          = '10.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '200.150.10.20';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

        $request = new request();

        $this->assertSame('200.150.10.20', $request->ip());
        $this->assertTrue($request->is_secure());
    }

    // ─── Configuração ───────────────────────────────────────────────────────

    public function test_config_formats_and_presets(): void
    {
        config::set('system.trusted_proxies', '10.0.0.0/8, cloudflare');
        $ranges = trusted_proxy::ranges();
        $this->assertContains('10.0.0.0/8', $ranges);
        $this->assertContains('173.245.48.0/20', $ranges);
        $this->assertContains('2606:4700::/32', $ranges);

        config::set('system.trusted_proxies', ['private']);
        $this->assertTrue(trusted_proxy::is_trusted('192.168.0.10'));
        $this->assertTrue(trusted_proxy::is_trusted('172.20.0.3'));
        $this->assertTrue(trusted_proxy::is_trusted('::1'));
        $this->assertFalse(trusted_proxy::is_trusted('8.8.8.8'));

        config::set('system.trusted_proxies', ['10.0.0.1', '*']);
        $this->assertSame(['*'], trusted_proxy::ranges());
        $this->assertTrue(trusted_proxy::is_trusted('8.8.8.8'));

        config::set('system.trusted_proxies', '');
        $this->assertSame([], trusted_proxy::ranges());

        config::set('system.trusted_proxies', 123);
        $this->assertSame([], trusted_proxy::ranges());
    }

    public function test_cloudflare_preset_trusts_cloudflare_ipv4_and_ipv6(): void
    {
        config::set('system.trusted_proxies', 'cloudflare');

        $server = ['REMOTE_ADDR' => '2606:4700::6810:84e5', 'HTTP_X_FORWARDED_FOR' => '189.40.1.2'];
        $this->assertSame('189.40.1.2', trusted_proxy::client_ip($server));

        $server = ['REMOTE_ADDR' => '104.16.1.1', 'HTTP_X_FORWARDED_FOR' => '189.40.1.2', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        $this->assertSame('189.40.1.2', trusted_proxy::client_ip($server));
        $this->assertTrue(trusted_proxy::is_secure($server));

        $this->assertFalse(trusted_proxy::is_trusted('8.8.8.8'));
    }

    public function test_ip_in_range(): void
    {
        $this->assertTrue(trusted_proxy::ip_in_range('192.168.1.10', '192.168.1.10'));
        $this->assertTrue(trusted_proxy::ip_in_range('192.168.1.10', '192.168.1.0/24'));
        $this->assertFalse(trusted_proxy::ip_in_range('192.168.2.10', '192.168.1.0/24'));
        $this->assertTrue(trusted_proxy::ip_in_range('172.31.255.255', '172.16.0.0/12'));
        $this->assertFalse(trusted_proxy::ip_in_range('172.32.0.0', '172.16.0.0/12'));
        $this->assertTrue(trusted_proxy::ip_in_range('1.2.3.4', '0.0.0.0/0'));
        $this->assertTrue(trusted_proxy::ip_in_range('2a06:98c7::1', '2a06:98c0::/29'));
        $this->assertFalse(trusted_proxy::ip_in_range('2a06:98c8::1', '2a06:98c0::/29'));

        // IPv4 contra faixa IPv6, máscara inválida e lixo nunca casam.
        $this->assertFalse(trusted_proxy::ip_in_range('10.0.0.1', '::/0'));
        $this->assertFalse(trusted_proxy::ip_in_range('10.0.0.1', '10.0.0.0/33'));
        $this->assertFalse(trusted_proxy::ip_in_range('10.0.0.1', '10.0.0.0/x'));
        $this->assertFalse(trusted_proxy::ip_in_range('lixo', '10.0.0.0/8'));
    }

    // ─── HTTPS ──────────────────────────────────────────────────────────────

    public function test_is_secure(): void
    {
        $this->assertTrue(trusted_proxy::is_secure(['HTTPS' => 'on']));
        $this->assertTrue(trusted_proxy::is_secure(['HTTPS' => '1']));
        $this->assertFalse(trusted_proxy::is_secure(['HTTPS' => 'off']));
        $this->assertTrue(trusted_proxy::is_secure(['REQUEST_SCHEME' => 'https']));

        config::set('system.trusted_proxies', ['10.0.0.1']);

        $this->assertTrue(trusted_proxy::is_secure(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https']));
        $this->assertTrue(trusted_proxy::is_secure(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'HTTPS, http']));
        $this->assertFalse(trusted_proxy::is_secure(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'http']));
        $this->assertTrue(trusted_proxy::is_secure(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_SSL' => 'on']));

        // Proto explícito vence o X-Forwarded-Ssl.
        $this->assertFalse(trusted_proxy::is_secure(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'http', 'HTTP_X_FORWARDED_SSL' => 'on']));

        // Outra origem: ignorado.
        $this->assertFalse(trusted_proxy::is_secure(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https']));
    }

    // ─── Host ───────────────────────────────────────────────────────────────

    public function test_host(): void
    {
        config::set('system.trusted_proxies', ['10.0.0.1']);
        $base = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_HOST' => 'interno:8080'];

        $this->assertSame('loja.com.br', trusted_proxy::host($base + ['HTTP_X_FORWARDED_HOST' => 'Loja.com.br']));
        $this->assertSame('loja.com.br:8443', trusted_proxy::host($base + ['HTTP_X_FORWARDED_HOST' => 'loja.com.br:8443']));

        // Porta encaminhada só entra quando não é a padrão do esquema.
        $this->assertSame('loja.com.br', trusted_proxy::host($base + ['HTTP_X_FORWARDED_HOST' => 'loja.com.br', 'HTTP_X_FORWARDED_PORT' => '80']));
        $this->assertSame('loja.com.br:8080', trusted_proxy::host($base + ['HTTP_X_FORWARDED_HOST' => 'loja.com.br', 'HTTP_X_FORWARDED_PORT' => '8080']));
        $this->assertSame('loja.com.br', trusted_proxy::host($base + ['HTTP_X_FORWARDED_HOST' => 'loja.com.br', 'HTTP_X_FORWARDED_PORT' => '443', 'HTTP_X_FORWARDED_PROTO' => 'https']));

        // Host com caractere estranho cai no HTTP_HOST.
        foreach (['evil.com/x', 'a@b.com', 'a b.com', "loja.com\r\nX: y"] as $bad) {
            $this->assertSame('interno:8080', trusted_proxy::host($base + ['HTTP_X_FORWARDED_HOST' => $bad]), $bad);
        }

        $this->assertSame('localhost', trusted_proxy::host([]));
        $this->assertSame('[::1]:8000', trusted_proxy::host(['HTTP_HOST' => '[::1]:8000']));
    }

    public function test_url_manager_domain_uses_forwarded_host(): void
    {
        config::set('system.trusted_proxies', ['10.0.0.1']);
        $_SERVER['REMOTE_ADDR']           = '10.0.0.1';
        $_SERVER['HTTP_HOST']             = 'interno';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'loja.com.br:8443';
        url_manager::reset_cache();

        $this->assertSame('loja.com.br', url_manager::get_domain());
    }
}
