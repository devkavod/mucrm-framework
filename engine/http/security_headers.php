<?php

namespace MUCRM\engine\http;

use MUCRM\engine\core\config;
use InvalidArgumentException;

/**
 * Security headers on the response: CSP (optional), HSTS, and
 * X-Content-Type-Options. CSP is off by default; HSTS only on HTTPS;
 * CSP only on HTML. API/JSON does not get the page policy.
 *
 * The kernel registers the send. Adjust it in config/security.php
 * (php mucrm publish:security).
 */
final class security_headers
{
    private static bool $registered = false;

    /**
     * Built-in restrictive CSP (own origin).
     * Used when CSP is on and no valid policy was given.
     * Does not include 'unsafe-inline', 'unsafe-eval', or broad wildcards.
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
     * Builds the headers for the response type and the request scheme.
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
            $csp = self::resolve_csp_header();

            if ($csp !== null) {
                $out[$csp['name']] = $csp['value'];
            }
        }

        return $out;
    }

    /**
     * Resolves the CSP header from config.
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

        // null = the built-in restrictive policy. Empty string or whitespace = invalid.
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
     * Normalizes the CSP config (current format and the legacy one).
     *
     * Current:
     *   ['enabled' => false, 'mode' => 'enforce', 'policy' => null]
     *
     * Legacy:
     *   non-empty string → CSP enforce with that policy
     *   null → off (the current default)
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

        // Legacy: string = custom policy (enforce).
        if (is_string($raw) && trim($raw) !== '') {
            return [
                'enabled' => true,
                'mode'    => 'enforce',
                'policy'  => $raw,
            ];
        }

        // null / empty / unexpected types → CSP off.
        return [
            'enabled' => false,
            'mode'    => 'enforce',
            'policy'  => null,
        ];
    }

    /**
     * Validates the CSP policy: not empty, and no CRLF or control bytes.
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
     * Blocks injecting extra headers through CRLF or NUL.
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
     * HTTPS directly, or through a trusted proxy (X-Forwarded-Proto only counts from a
     * proxy listed in system.trusted_proxies).
     */
    public static function is_https(): bool
    {
        return trusted_proxy::is_secure();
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
     * Registers header sending for the moment PHP sends the response.
     * Can be called more than once; it registers only once.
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
     * Sends the headers based on the Content-Type already set (or HTML by default).
     * Does not duplicate names already on the response.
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
     * Tests only: clears the registration flag.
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
