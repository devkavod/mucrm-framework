<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\core\kernel;
use MUCRM\engine\template\view;

/**
 * Modo manutenção.
 *
 *   php mucrm down                  o site responde 503 (página errors.503)
 *   php mucrm down --secret         idem, e /{segredo} libera o acesso neste navegador
 *   php mucrm down --retry=60       manda Retry-After: 60
 *   php mucrm up                    volta ao ar
 *
 * O estado fica em storage/framework/down (JSON). Enquanto ele existe, toda requisição
 * HTTP recebe 503 antes do roteador, e cron:run e jobs:run não executam nada. Quem abre
 * /{segredo} recebe o cookie mucrm_maintenance e navega normalmente. O tema pode
 * personalizar a página em themes/{tema}/php/errors/503.mucrm.php
 * (php mucrm publish:view errors.503).
 */
final class maintenance
{
    public const COOKIE = 'mucrm_maintenance';

    /** Duração do cookie de acesso: 12 horas. */
    private const COOKIE_TTL = 43200;

    /** Arquivo que liga o modo manutenção. */
    public static function file(): string
    {
        return kernel::base_path('storage/framework/down');
    }

    /** Indica se a aplicação está em modo manutenção. */
    public static function active(): bool
    {
        return is_file(self::file());
    }

    /**
     * Dados do modo manutenção, ou null fora dele. Um arquivo ilegível ainda conta como
     * manutenção, só que sem segredo.
     *
     * @return array{time: int, secret: string|null, retry: int|null}|null
     */
    public static function data(): ?array
    {
        if (!self::active()) {
            return null;
        }

        $data = json_decode((string) @file_get_contents(self::file()), true);
        $data = is_array($data) ? $data : [];

        $secret = $data['secret'] ?? null;
        $retry  = (int) ($data['retry'] ?? 0);

        return [
            'time'   => (int) ($data['time'] ?? 0),
            'secret' => is_string($secret) && self::valid_secret($secret) ? $secret : null,
            'retry'  => $retry > 0 ? $retry : null,
        ];
    }

    /**
     * Liga o modo manutenção (ou troca as opções, se ele já estiver ligado).
     *
     * @throws \RuntimeException Se o arquivo não puder ser gravado.
     */
    public static function enable(?string $secret = null, ?int $retry = null): void
    {
        if ($secret !== null && !self::valid_secret($secret)) {
            throw new \InvalidArgumentException('O segredo só pode ter letras, números, - e _.');
        }

        $file = self::file();
        $dir  = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Não foi possível criar a pasta {$dir}.");
        }

        $json = json_encode([
            'time'   => time(),
            'secret' => $secret,
            'retry'  => $retry !== null && $retry > 0 ? $retry : null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($file, $json . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('Não foi possível gravar storage/framework/down (verifique a permissão de escrita).');
        }
    }

    /**
     * Desliga o modo manutenção.
     *
     * @return bool false se ele já estava desligado.
     */
    public static function disable(): bool
    {
        if (!self::active()) {
            return false;
        }

        if (!@unlink(self::file()) && self::active()) {
            throw new \RuntimeException('Não foi possível apagar storage/framework/down (verifique a permissão de escrita).');
        }

        return true;
    }

    /** Segredo aleatório para php mucrm down --secret. */
    public static function generate_secret(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Valor do cookie de acesso para um segredo (o segredo não vai para o cookie). */
    public static function token(string $secret): string
    {
        return hash_hmac('sha256', 'mucrm-maintenance', $secret);
    }

    /**
     * O que fazer com uma requisição:
     *  - 'up'     fora da manutenção;
     *  - 'pass'   em manutenção, mas o navegador tem o cookie de acesso;
     *  - 'bypass' em manutenção, e o caminho é /{segredo}: grava o cookie e redireciona;
     *  - 'down'   em manutenção: responde 503.
     *
     * @param string               $path    Caminho da requisição ('/', '/admin'...).
     * @param array<string, mixed> $cookies Normalmente $_COOKIE.
     */
    public static function decide(string $path, array $cookies): string
    {
        $data = self::data();

        if ($data === null) {
            return 'up';
        }

        $secret = $data['secret'];

        if ($secret === null) {
            return 'down';
        }

        $cookie = $cookies[self::COOKIE] ?? null;

        if (is_string($cookie) && hash_equals(self::token($secret), $cookie)) {
            return 'pass';
        }

        if (hash_equals('/' . $secret, '/' . trim($path, '/'))) {
            return 'bypass';
        }

        return 'down';
    }

    /**
     * Chamado pelo kernel antes do roteador. Responde a requisição quando o site está em
     * manutenção e devolve true; devolve false quando ela deve seguir normalmente.
     */
    public static function intercept(): bool
    {
        $route = $_GET['route'] ?? '/';
        $path  = '/' . trim(is_string($route) ? $route : '/', '/');

        $decision = self::decide($path, $_COOKIE);

        if ($decision === 'up' || $decision === 'pass') {
            return false;
        }

        kernel::flush_output_buffers();

        if ($decision === 'bypass') {
            $base = self::base_url_path();

            setcookie(self::COOKIE, self::token((string) self::data()['secret']), [
                'expires'  => time() + self::COOKIE_TTL,
                'path'     => $base,
                'secure'   => self::is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            header('Location: ' . $base, true, 302);

            return true;
        }

        $retry = self::data()['retry'] ?? null;

        \MUCRM\engine\http\status::send(503);
        header('Cache-Control: no-store');

        if ($retry !== null) {
            header('Retry-After: ' . $retry);
        }

        [$type, $body] = self::page($path, (string) ($_SERVER['HTTP_ACCEPT'] ?? ''));

        header("Content-Type: {$type}; charset=utf-8");
        echo $body;

        return true;
    }

    /**
     * Corpo da resposta 503: JSON em /api e quando o Accept pede JSON; senão, a página
     * errors.503 (a do tema prevalece sobre a do engine).
     *
     * @return array{0: string, 1: string} [content type, corpo]
     */
    public static function page(string $path, string $accept = ''): array
    {
        $path = '/' . trim($path, '/');

        if ($path === '/api' || str_starts_with($path, '/api/') || str_contains(strtolower($accept), 'application/json')) {
            return ['application/json', (string) json_encode([
                'success' => false,
                'code'    => 503,
                'error'   => 'Aplicação em manutenção.',
            ], JSON_UNESCAPED_UNICODE)];
        }

        return ['text/html', view::render_error(503, ['error' => 503, 'retry' => self::data()['retry'] ?? null])];
    }

    private static function valid_secret(string $secret): bool
    {
        return preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $secret) === 1;
    }

    /** Pasta do index.php na URL ('/' na raiz do domínio). */
    private static function base_url_path(): string
    {
        $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

        return $base . '/';
    }

    private static function is_https(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));

        return ($https !== '' && $https !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }
}
