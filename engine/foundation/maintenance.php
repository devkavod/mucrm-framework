<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\core\kernel;
use MUCRM\engine\support\url_manager;
use MUCRM\engine\template\view;

/**
 * Maintenance mode.
 *
 *   php mucrm down                  the site answers 503 (errors.503 page)
 *   php mucrm down --secret         same, and /{secret} unlocks this browser
 *   php mucrm down --retry=60       sends Retry-After: 60
 *   php mucrm up                    back online
 *
 * State lives in storage/framework/down (JSON). While it exists, every HTTP
 * request gets 503 before the router, and cron:run and jobs:run do nothing.
 * Opening /{secret} sets the mucrm_maintenance cookie and browsing continues.
 * The theme can customize the page at themes/{theme}/errors/503.mucrm.php
 * (php mucrm publish:view errors.503).
 */
final class maintenance
{
    public const COOKIE = 'mucrm_maintenance';

    /** How long the cookie that lets the browser in lasts: 12 hours. */
    private const COOKIE_TTL = 43200;

    /** File that turns maintenance mode on. */
    public static function file(): string
    {
        return kernel::base_path('storage/framework/down');
    }

    /** Whether the application is in maintenance mode. */
    public static function active(): bool
    {
        return is_file(self::file());
    }

    /**
     * Maintenance data, or null when it is off. An unreadable file still counts as
     * maintenance, just with no secret.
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
     * Turns maintenance mode on (or replaces the options if it is already on).
     *
     * @throws \RuntimeException When the file cannot be written.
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
     * Turns maintenance mode off.
     *
     * @return bool false if it was already off.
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

    /** Random secret for php mucrm down --secret. */
    public static function generate_secret(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Value of the cookie that lets the browser in: a hash, so the cookie does not show the secret. */
    public static function token(string $secret): string
    {
        return hash_hmac('sha256', 'mucrm-maintenance', $secret);
    }

    /**
     * What to do with a request:
     *  - 'up'     not in maintenance;
     *  - 'pass'   in maintenance, but the browser has the bypass cookie;
     *  - 'bypass' in maintenance, and the path is /{secret}: set the cookie and redirect;
     *  - 'down'   in maintenance: answer 503.
     *
     * @param string               $path    Request path ('/', '/admin'...).
     * @param array<string, mixed> $cookies Usually $_COOKIE.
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
     * Called by the kernel before the router. Answers the request when the site is in
     * maintenance and returns true; returns false when it should continue as usual.
     */
    public static function intercept(): bool
    {
        $path = url_manager::request_path();

        $decision = self::decide($path, $_COOKIE);

        if ($decision === 'up' || $decision === 'pass') {
            return false;
        }

        kernel::flush_output_buffers();

        if ($decision === 'bypass') {
            $base = self::base_url_path();

            \MUCRM\engine\http\headers::cookie(self::COOKIE, self::token((string) self::data()['secret']), [
                'expires'  => time() + self::COOKIE_TTL,
                'path'     => $base,
                'secure'   => self::is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            \MUCRM\engine\http\headers::set('Location: ' . $base, true, 302);

            return true;
        }

        $retry = self::data()['retry'] ?? null;

        \MUCRM\engine\http\status::send(503);
        \MUCRM\engine\http\headers::set('Cache-Control: no-store');

        if ($retry !== null) {
            \MUCRM\engine\http\headers::set('Retry-After: ' . $retry);
        }

        [$type, $body] = self::page($path, (string) ($_SERVER['HTTP_ACCEPT'] ?? ''));

        \MUCRM\engine\http\headers::set("Content-Type: {$type}; charset=utf-8");
        echo $body;

        return true;
    }

    /**
     * Body of the 503: JSON on /api and when Accept asks for JSON; otherwise the
     * errors.503 page (the theme's wins over the engine's).
     *
     * @return array{0: string, 1: string} [content type, body]
     */
    public static function page(string $path, string $accept = ''): array
    {
        $path = '/' . trim($path, '/');

        if (\MUCRM\engine\support\url_manager::is_api_path($path) || str_contains(strtolower($accept), 'application/json')) {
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

    /** index.php folder in the URL ('/' at the domain root). */
    private static function base_url_path(): string
    {
        return url_manager::base_path() . '/';
    }

    private static function is_https(): bool
    {
        return \MUCRM\engine\http\trusted_proxy::is_secure();
    }
}
