<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\core\config;
use MUCRM\engine\http\middleware\middleware_registry;
use MUCRM\engine\http\middleware\security_headers as security_headers_middleware;
use MUCRM\engine\http\security_headers;
use PHPUnit\Framework\TestCase;

/**
 * Cabeçalhos de segurança: CSP em HTML, HSTS só em HTTPS.
 */
class security_headers_test extends TestCase
{
    protected function setUp(): void
    {
        config::set('security.headers.enabled', true);
        config::set('security.headers.csp', null);
        config::set('security.headers.hsts.enabled', true);
        config::set('security.headers.hsts.max_age', 31536000);
        config::set('security.headers.hsts.include_subdomains', true);
        config::set('security.headers.hsts.preload', false);
        config::set('security.headers.x_content_type_options', 'nosniff');
        config::set('system.debug', false);
        security_headers::reset();
    }

    public function test_html_em_https_leva_csp_hsts_e_nosniff(): void
    {
        $headers = security_headers::headers_for(true, 'text/html; charset=UTF-8');

        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame(
            'max-age=31536000; includeSubDomains',
            $headers['Strict-Transport-Security']
        );
        $this->assertArrayHasKey('Content-Security-Policy', $headers);
        $this->assertStringContainsString("frame-ancestors 'self'", $headers['Content-Security-Policy']);
        $this->assertStringContainsString("default-src 'self'", $headers['Content-Security-Policy']);
    }

    public function test_http_nao_envia_hsts(): void
    {
        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertArrayNotHasKey('Strict-Transport-Security', $headers);
        $this->assertArrayHasKey('Content-Security-Policy', $headers);
    }

    public function test_json_nao_recebe_csp(): void
    {
        $headers = security_headers::headers_for(true, 'application/json; charset=utf-8');

        $this->assertArrayNotHasKey('Content-Security-Policy', $headers);
        $this->assertArrayHasKey('Strict-Transport-Security', $headers);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
    }

    public function test_desligado_nao_envia_nada(): void
    {
        config::set('security.headers.enabled', false);

        $this->assertSame([], security_headers::headers_for(true, 'text/html'));
    }

    public function test_csp_customizado_substitui_o_padrao(): void
    {
        config::set('security.headers.csp', "default-src 'none'; frame-ancestors 'none'");

        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertSame(
            "default-src 'none'; frame-ancestors 'none'",
            $headers['Content-Security-Policy']
        );
    }

    public function test_debug_libera_vite_no_csp(): void
    {
        config::set('system.debug', true);

        $csp = security_headers::default_csp();

        $this->assertStringContainsString('http://localhost:5173', $csp);
        $this->assertStringContainsString('ws://127.0.0.1:5173', $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
    }

    public function test_hsts_preload_e_sem_subdominios(): void
    {
        config::set('security.headers.hsts.include_subdomains', false);
        config::set('security.headers.hsts.preload', true);
        config::set('security.headers.hsts.max_age', 60);

        $headers = security_headers::headers_for(true, 'application/json');

        $this->assertSame('max-age=60; preload', $headers['Strict-Transport-Security']);
    }

    public function test_is_https_respeita_https_e_forwarded_proto(): void
    {
        $backup = $_SERVER;

        try {
            $_SERVER = [];
            $this->assertFalse(security_headers::is_https());

            $_SERVER['HTTPS'] = 'on';
            $this->assertTrue(security_headers::is_https());

            $_SERVER = ['HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https'];
            $this->assertTrue(security_headers::is_https());
        } finally {
            $_SERVER = $backup;
        }
    }

    public function test_middleware_registra_e_alias_built_in(): void
    {
        $this->assertSame(
            security_headers_middleware::class,
            middleware_registry::resolve('security.headers')
        );

        $mw = new security_headers_middleware();
        $this->assertSame('security.headers', $mw->get_alias());
        $this->assertTrue($mw->handle());
    }
}
