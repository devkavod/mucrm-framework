<?php

namespace MUCRM\engine\http;

use MUCRM\engine\core\config;
use InvalidArgumentException;

/**
 * Cabeçalhos de segurança da resposta: CSP (opcional), HSTS e
 * X-Content-Type-Options. CSP vem desativado por padrão; HSTS só em HTTPS;
 * CSP só em HTML. API/JSON não recebe a política de página.
 *
 * O kernel registra o envio. Ajuste em config/security.php
 * (php mucrm publish:security).
 */
final class security_headers
{
    private static bool $registered = false;

    /**
     * Política CSP restritiva nativa (origem própria).
     * Usada quando o CSP está ativo e nenhuma policy válida foi informada.
     * Não inclui 'unsafe-inline', 'unsafe-eval' nem curingas amplos.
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
     * Resolve o cabeçalho CSP a partir da configuração.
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

        // null = política restritiva nativa. String vazia/whitespace = inválida.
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
     * Normaliza a configuração CSP (formato novo e legado).
     *
     * Novo:
     *   ['enabled' => false, 'mode' => 'enforce', 'policy' => null]
     *
     * Legado:
     *   string não vazia → CSP enforce com essa política
     *   null → desativado (padrão atual)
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

        // Legado: string = política customizada (enforce).
        if (is_string($raw) && trim($raw) !== '') {
            return [
                'enabled' => true,
                'mode'    => 'enforce',
                'policy'  => $raw,
            ];
        }

        // null / vazio / tipos inesperados → CSP desligado.
        return [
            'enabled' => false,
            'mode'    => 'enforce',
            'policy'  => null,
        ];
    }

    /**
     * Valida a política CSP: não vazia e sem CRLF / bytes de controle.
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
     * Impede injeção de novos cabeçalhos via CRLF / NUL.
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
     * Não duplica nomes já presentes na resposta.
     */
    public static function send(): void
    {
        $content_type = self::current_content_type();

        foreach (self::headers_for(self::is_https(), $content_type) as $name => $value) {
            if (self::header_present($name)) {
                continue;
            }

            header($name . ': ' . $value, true);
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

    private static function header_present(string $name): bool
    {
        $prefix = strtolower($name) . ':';

        foreach (headers_list() as $line) {
            if (str_starts_with(strtolower($line), $prefix)) {
                return true;
            }
        }

        return false;
    }
}
