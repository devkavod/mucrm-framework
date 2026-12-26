<?php

namespace MUCRM\Tests\http;

use InvalidArgumentException;
use MUCRM\engine\core\config;
use MUCRM\engine\http\middleware\middleware_registry;
use MUCRM\engine\http\middleware\security_headers as security_headers_middleware;
use MUCRM\engine\http\security_headers;
use PHPUnit\Framework\TestCase;

/**
 * Cabeçalhos de segurança: CSP opcional (off por padrão), HSTS só em HTTPS.
 */
class security_headers_test extends TestCase
{
    protected function setUp(): void
    {
        config::set('security.headers.enabled', true);
        config::set('security.headers.csp', [
            'enabled' => false,
            'mode'    => 'enforce',
            'policy'  => null,
        ]);
        config::set('security.headers.hsts.enabled', true);
        config::set('security.headers.hsts.max_age', 31536000);
        config::set('security.headers.hsts.include_subdomains', true);
        config::set('security.headers.hsts.preload', false);
        config::set('security.headers.x_content_type_options', 'nosniff');
        config::set('system.debug', false);
        security_headers::reset();
    }

    public function test_csp_desativado_por_padrao(): void
    {
        $cfg = security_headers::csp_config();

        $this->assertFalse($cfg['enabled']);
        $this->assertSame('enforce', $cfg['mode']);
        $this->assertNull($cfg['policy']);
    }

    public function test_html_em_https_sem_csp_ainda_envia_hsts_e_nosniff(): void
    {
        $headers = security_headers::headers_for(true, 'text/html; charset=UTF-8');

        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame(
            'max-age=31536000; includeSubDomains',
            $headers['Strict-Transport-Security']
        );
        $this->assertArrayNotHasKey('Content-Security-Policy', $headers);
        $this->assertArrayNotHasKey('Content-Security-Policy-Report-Only', $headers);
    }

    public function test_http_nao_envia_hsts_nem_csp_quando_desligado(): void
    {
        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertArrayNotHasKey('Strict-Transport-Security', $headers);
        $this->assertArrayNotHasKey('Content-Security-Policy', $headers);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
    }

    public function test_html_nao_abre_em_iframe_de_outro_site(): void
    {
        $this->assertSame('SAMEORIGIN', security_headers::headers_for(false, 'text/html')['X-Frame-Options']);
        $this->assertArrayNotHasKey('X-Frame-Options', security_headers::headers_for(false, 'application/json'));

        config::set('security.headers.x_frame_options', '');

        try {
            $this->assertArrayNotHasKey('X-Frame-Options', security_headers::headers_for(false, 'text/html'));
        } finally {
            config::set('security.headers.x_frame_options', 'SAMEORIGIN');
        }
    }

    public function test_json_nao_recebe_csp_mesmo_com_csp_ativo(): void
    {
        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'enforce',
            'policy'  => "default-src 'self'",
        ]);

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

    public function test_csp_enforce_quando_ativado(): void
    {
        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'enforce',
            'policy'  => "default-src 'self'; img-src 'self' data: https:; script-src 'self'",
        ]);

        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertArrayHasKey('Content-Security-Policy', $headers);
        $this->assertArrayNotHasKey('Content-Security-Policy-Report-Only', $headers);
        $this->assertSame(
            "default-src 'self'; img-src 'self' data: https:; script-src 'self'",
            $headers['Content-Security-Policy']
        );
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
    }

    public function test_csp_report_only_quando_configurado(): void
    {
        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'report-only',
            'policy'  => "default-src 'self'",
        ]);

        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertArrayNotHasKey('Content-Security-Policy', $headers);
        $this->assertArrayHasKey('Content-Security-Policy-Report-Only', $headers);
        $this->assertSame("default-src 'self'", $headers['Content-Security-Policy-Report-Only']);
    }

    public function test_mode_disabled_prevalece_sobre_enabled_true(): void
    {
        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'disabled',
            'policy'  => "default-src 'none'",
        ]);

        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertArrayNotHasKey('Content-Security-Policy', $headers);
        $this->assertArrayNotHasKey('Content-Security-Policy-Report-Only', $headers);
    }

    public function test_csp_ativo_sem_policy_usa_padrao_restritivo(): void
    {
        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'enforce',
            'policy'  => null,
        ]);

        $headers = security_headers::headers_for(false, 'text/html');
        $csp = $headers['Content-Security-Policy'];

        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $this->assertStringNotContainsString('*', $csp);
    }

    public function test_default_csp_nao_libera_inline_nem_eval(): void
    {
        $csp = security_headers::default_csp();

        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("style-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
    }

    public function test_rejeita_policy_vazia_quando_ativa(): void
    {
        $this->expectException(InvalidArgumentException::class);

        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'enforce',
            'policy'  => '   ',
        ]);

        security_headers::headers_for(false, 'text/html');
    }

    public function test_rejeita_injecao_crlf_na_policy(): void
    {
        $this->expectException(InvalidArgumentException::class);

        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'enforce',
            'policy'  => "default-src 'self'\r\nX-Injected: evil",
        ]);

        security_headers::headers_for(false, 'text/html');
    }

    public function test_rejeita_mode_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);

        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'block-everything',
            'policy'  => "default-src 'self'",
        ]);

        security_headers::csp_config();
    }

    public function test_legado_string_csp_ativa_enforce(): void
    {
        config::set('security.headers.csp', "default-src 'none'; frame-ancestors 'none'");

        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertSame(
            "default-src 'none'; frame-ancestors 'none'",
            $headers['Content-Security-Policy']
        );
    }

    public function test_legado_null_mantem_csp_desligado(): void
    {
        config::set('security.headers.csp', null);

        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertArrayNotHasKey('Content-Security-Policy', $headers);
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

            // Cabeçalho de qualquer cliente não vale: só de proxy confiável.
            $_SERVER = ['HTTPS' => 'off', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'];
            $this->assertFalse(security_headers::is_https());

            config::set('system.trusted_proxies', ['203.0.113.9']);
            $this->assertTrue(security_headers::is_https());
        } finally {
            $_SERVER = $backup;
            config::set('system.trusted_proxies', null);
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

    public function test_nao_altera_policy_do_desenvolvedor(): void
    {
        $custom = "default-src 'self'; script-src 'self' https://cdn.example.com";

        config::set('security.headers.csp', [
            'enabled' => true,
            'mode'    => 'enforce',
            'policy'  => $custom,
        ]);

        $headers = security_headers::headers_for(false, 'text/html');

        $this->assertSame($custom, $headers['Content-Security-Policy']);
    }
}
