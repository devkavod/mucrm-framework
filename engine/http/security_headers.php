<?php

namespace MUCRM\engine\http;

use MUCRM\engine\core\config;
use InvalidArgumentException;

/**
 * Security headers of the response:
 *
 *   - CSP: which scripts, styles and images the page may load. Off by default, only on HTML;
 *   - HSTS: tells the browser to always use HTTPS. Sent only on HTTPS;
 *   - X-Frame-Options: other sites cannot show this page inside theirs;
 *   - X-Content-Type-Options: the browser does not guess the file type.
 *
 * The kernel already sends them. Adjust them in config/security.php
 * (php mucrm publish:security).
 */
final class security_headers
{
    private static bool $registered = false;

    /**
     * CSP used when it is on and the config has no valid one: only files from this same site.
     * It does not include 'unsafe-inline', 'unsafe-eval', or '*'.
     */
    public static function default_csp(): string
    {
        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "object-src 'none'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "style-src 'self'",
            "script-src 'self'",
            "connect-src 'self'",
        ]);
    }

    /**
     * The headers for this type of response, over HTTPS or not.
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
            $out['X-Content-Type-Options'] = self::sanitize_header_value($nosniff, 'X-Content-Type-Options');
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
            // Another site cannot put the page in an iframe to steal clicks. An empty string turns it off.
            $frame = config::get('security.headers.x_frame_options', 'SAMEORIGIN');

            if (is_string($frame) && $frame !== '') {
                $out['X-Frame-Options'] = self::sanitize_header_value($frame, 'X-Frame-Options');
            }

            $csp = self::resolve_csp_header();

            if ($csp !== null) {
                $out[$csp['name']] = $csp['value'];
            }
        }

        return $out;
    }

    /**
     * The CSP header according to the config, or null when it is off.
     *
     * @return array{name: string, value: string}|null
     */
    public static function resolve_csp_header(): ?array
    {
        $cfg = self::csp_config();

        if (!$cfg['enabled'] || $cfg['mode'] === 'disabled') {
            return null;
        }

        $policy = $cfg['policy'];

        // null = the framework's strict CSP. Empty text or only spaces = invalid.
        if ($policy === null) {
            $policy = self::default_csp();
        } elseif (!is_string($policy) || trim($policy) === '') {
            throw new InvalidArgumentException(
                'security.headers.csp.policy não pode ser vazia quando o CSP está ativo.'
            );
        }

        $policy = self::sanitize_csp_policy($policy);

        $name = $cfg['mode'] === 'report-only'
            ? 'Content-Security-Policy-Report-Only'
            : 'Content-Security-Policy';

        return [
            'name'  => $name,
            'value' => $policy,
        ];
    }

    /**
     * Reads the CSP config, which can be written in two ways.
     *
     * As an array:
     *   ['enabled' => false, 'mode' => 'enforce', 'policy' => null]
     *
     * As text or null:
     *   text → CSP on, with this policy
     *   null → off
     *
     * @return array{enabled: bool, mode: string, policy: ?string}
     */
    public static function csp_config(): array
    {
        $raw = config::get('security.headers.csp', null);

        if (is_array($raw)) {
            $mode = strtolower(trim((string) ($raw['mode'] ?? 'enforce')));

            if (!in_array($mode, ['enforce', 'report-only', 'disabled'], true)) {
                throw new InvalidArgumentException(
                    'security.headers.csp.mode deve ser enforce, report-only ou disabled.'
                );
            }

            $enabled = (bool) ($raw['enabled'] ?? false);
            $policy  = $raw['policy'] ?? null;

            if ($policy !== null && !is_string($policy)) {
                throw new InvalidArgumentException(
                    'security.headers.csp.policy deve ser string ou null.'
                );
            }

            if ($mode === 'disabled') {
                $enabled = false;
            }

            return [
                'enabled' => $enabled,
                'mode'    => $mode,
                'policy'  => $policy,
            ];
        }

        // Text: CSP on, with this policy.
        if (is_string($raw) && trim($raw) !== '') {
            return [
                'enabled' => true,
                'mode'    => 'enforce',
                'policy'  => $raw,
            ];
        }

        // null, empty or another type: CSP off.
        return [
            'enabled' => false,
            'mode'    => 'enforce',
            'policy'  => null,
        ];
    }

    /**
     * Checks the CSP text: not empty, and with no line breaks or control characters.
     */
    public static function sanitize_csp_policy(string $policy): string
    {
        $policy = trim($policy);

        if ($policy === '') {
            throw new InvalidArgumentException(
                'security.headers.csp.policy não pode ser vazia quando o CSP está ativo.'
            );
        }

        return self::sanitize_header_value($policy, 'Content-Security-Policy');
    }

    /**
     * Refuses line breaks and NUL, which could add another header to the response.
     */
    public static function sanitize_header_value(string $value, string $header_name): string
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException(
                "Valor inválido para {$header_name}: caracteres de controle (CRLF/NUL) não são permitidos."
            );
        }

        return $value;
    }

    /**
     * Is the request on HTTPS? It can be direct, or through a proxy listed in
     * system.trusted_proxies (only then X-Forwarded-Proto is believed).
     */
    public static function is_https(): bool
    {
        return trusted_proxy::is_secure();
    }

    /** Is it an HTML response? An empty Content-Type counts as HTML, PHP's default. */
    public static function is_html_content_type(string $content_type): bool
    {
        $type = strtolower(trim(explode(';', $content_type)[0]));

        if ($type === '' || str_starts_with($type, 'text/html')) {
            return true;
        }

        return false;
    }

    /**
     * Makes PHP send these headers together with the response. Calling it again has no effect.
     */
    public static function register(): void
    {
        if (self::$registered || PHP_SAPI === 'cli' || headers::sent()) {
            return;
        }

        self::$registered = true;

        header_register_callback(static function (): void {
            self::send();
        });
    }

    /**
     * Sends the headers for the Content-Type of the response (HTML when there is none).
     * A header the response already has is not repeated.
     */
    public static function send(): void
    {
        $content_type = self::current_content_type();

        foreach (self::headers_for(self::is_https(), $content_type) as $name => $value) {
            if (self::header_present($name)) {
                continue;
            }

            headers::set($name . ': ' . $value, true);
        }
    }

    /**
     * Tests only: allows register() to run again.
     */
    public static function reset(): void
    {
        self::$registered = false;
    }

    private static function current_content_type(): string
    {
        foreach (headers::all() as $line) {
            if (stripos($line, 'Content-Type:') === 0) {
                return trim(substr($line, strlen('Content-Type:')));
            }
        }

        return 'text/html';
    }

    private static function header_present(string $name): bool
    {
        $prefix = strtolower($name) . ':';

        foreach (headers::all() as $line) {
            if (str_starts_with(strtolower($line), $prefix)) {
                return true;
            }
        }

        return false;
    }
}
