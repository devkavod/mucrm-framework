<?php

namespace MUCRM\engine\http;

use MUCRM\engine\core\config;

/**
 * Cabeçalhos de segurança da resposta: CSP (com frame-ancestors), HSTS e
 * X-Content-Type-Options. CSP só em HTML; HSTS só em HTTPS. API/JSON não
 * recebe a política de página.
 *
 * O kernel registra o envio. Ajuste em config/security.php
 * (php mucrm publish:security).
 */
final class security_headers
{
    private static bool $registered = false;

    /**
     * Política CSP padrão (origem própria). Em debug, libera o Vite local.
     */
    public static function default_csp(): string
    {
        $parts = [
            "default-src 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "object-src 'none'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "style-src 'self' 'unsafe-inline'",
            "script-src 'self'",
            "connect-src 'self'",
        ];

        if ((bool) config::get('system.debug', false)) {
            // Vite (npm run dev) costuma servir em :5173.
            $vite = 'http://localhost:5173 http://127.0.0.1:5173';
            $ws   = 'ws://localhost:5173 ws://127.0.0.1:5173';
            $parts = [
                "default-src 'self'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors 'self'",
                "object-src 'none'",
                "img-src 'self' data: blob: {$vite}",
                "font-src 'self' data:",
                "style-src 'self' 'unsafe-inline' {$vite}",
                "script-src 'self' 'unsafe-inline' 'unsafe-eval' {$vite}",
                "connect-src 'self' {$vite} {$ws}",
            ];
        }

        return implode('; ', $parts);
    }

    /**
     * Monta os cabeçalhos para o tipo de resposta e o esquema da requisição.
     *
     * @return array<string, string>
     */
    public static function headers_for(bool $https, string $content_type = 'text/html'): array
    {
        if (!(bool) config::get('security.headers.enabled', true)) {
            return [];
        }

        $out = [];

        $nosniff = config::get('security.headers.x_content_type_options', 'nosniff');

        if (is_string($nosniff) && $nosniff !== '') {
            $out['X-Content-Type-Options'] = $nosniff;
        }

        if ($https && (bool) config::get('security.headers.hsts.enabled', true)) {
            $max_age = (int) config::get('security.headers.hsts.max_age', 31536000);
            $hsts    = 'max-age=' . max(0, $max_age);

            if ((bool) config::get('security.headers.hsts.include_subdomains', true)) {
                $hsts .= '; includeSubDomains';
            }

            if ((bool) config::get('security.headers.hsts.preload', false)) {
                $hsts .= '; preload';
            }

            $out['Strict-Transport-Security'] = $hsts;
        }

        if (self::is_html_content_type($content_type)) {
            $csp = config::get('security.headers.csp', null);
            $csp = is_string($csp) && $csp !== '' ? $csp : self::default_csp();
            $out['Content-Security-Policy'] = $csp;
        }

        return $out;
    }

    public static function is_https(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';

        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        $forwarded = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';

        return is_string($forwarded) && strtolower($forwarded) === 'https';
    }

    public static function is_html_content_type(string $content_type): bool
    {
        $type = strtolower(trim(explode(';', $content_type)[0]));

        if ($type === '' || str_starts_with($type, 'text/html')) {
            return true;
        }

        return false;
    }

    /**
     * Registra o envio dos cabeçalhos no momento em que o PHP manda a resposta.
     * Pode ser chamado mais de uma vez; só registra uma.
     */
    public static function register(): void
    {
        if (self::$registered || PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        self::$registered = true;

        header_register_callback(static function (): void {
            self::send();
        });
    }

    /**
     * Envia os cabeçalhos com base no Content-Type já definido (ou HTML por padrão).
     */
    public static function send(): void
    {
        $content_type = self::current_content_type();

        foreach (self::headers_for(self::is_https(), $content_type) as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    /**
     * Só para testes: limpa o flag de registro.
     */
    public static function reset(): void
    {
        self::$registered = false;
    }

    private static function current_content_type(): string
    {
        foreach (headers_list() as $line) {
            if (stripos($line, 'Content-Type:') === 0) {
                return trim(substr($line, strlen('Content-Type:')));
            }
        }

        return 'text/html';
    }
}
