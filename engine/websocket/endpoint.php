<?php

namespace MUCRM\engine\websocket;

use MUCRM\engine\core\kernel;
use MUCRM\engine\http\headers;
use MUCRM\engine\http\middleware\authenticate_api;
use MUCRM\engine\http\middleware\middleware_registry;
use MUCRM\engine\http\status;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\request;
use MUCRM\engine\support\session;
use MUCRM\engine\support\url_manager;

/**
 * The address the page calls before connecting to the WebSocket. The kernel calls it before the router.
 *
 *   GET /_websocket            200 {"url": "wss://site.com/ws", "token": "..."}
 *                              401 nobody signed in; 404 WebSocket off
 *   GET /_websocket/client.js  the client for .mucrm.php views (js_websocket())
 *
 * This request does not count as activity: a forgotten tab still loses its session after the
 * idle time, and the connection ends with it.
 *
 * Mobile apps and front ends on another domain ask with the API token (Authorization:
 * Bearer), and it goes through the project's api.allow and auth:api, like any /api route.
 */
final class endpoint
{
    public const PATH = '/_websocket';

    public const CLIENT = '/_websocket/client.js';

    /** Longest a connection lasts before the login is checked again, in seconds. */
    private const MAX_SECONDS = 3600;

    /** Answers these two addresses and returns true; any other request returns false. */
    public static function intercept(): bool
    {
        $path = url_manager::request_path();

        if ($path !== self::PATH && $path !== self::CLIENT) {
            return false;
        }

        if (!in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)) {
            self::json(405, ['message' => 'Método não permitido.']);
        } elseif (!websocket::enabled()) {
            self::json(404, ['message' => 'WebSocket desligado.']);
        } elseif ($path === self::CLIENT) {
            self::client();
        } elseif (request::current()->bearer_token() !== null) {
            self::api_credentials();
        } else {
            self::session_credentials();
        }

        return true;
    }

    /** Is this request the page asking for a token? session uses it to not mark activity. */
    public static function is_token_request(): bool
    {
        return (PHP_SAPI !== 'cli' || kernel::running_in_process()) && url_manager::request_path() === self::PATH;
    }

    /** <script> tag for a .mucrm.php view; nothing when there is nobody to notify. */
    public static function script(): string
    {
        if (!websocket::enabled() || auth::guards() === []) {
            return '';
        }

        $url = rtrim(url_manager::get_base_url(), '/') . self::CLIENT . '?v=' . substr(md5(self::source()), 0, 8);

        return '<script type="module" src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"></script>';
    }

    private static function api_credentials(): void
    {
        $registry = middleware_registry::all();

        foreach (['api.allow' => null, 'auth:api' => authenticate_api::class] as $alias => $default) {
            $class = $registry[$alias] ?? $default;

            if ($class === null) {
                continue;
            }

            // A refusal normally answers (401, 403) and ends the request right there.
            if (!(new $class())->handle()) {
                if (!headers::sent() && headers::status_code() < 400) {
                    self::json(403, ['message' => 'Acesso negado.']);
                }

                return;
            }
        }

        $user = request::current()->api_user();

        if ($user === null) {
            self::json(401, ['message' => 'Token de API inválido.']);

            return;
        }

        $expires = method_exists($user, 'current_access_token') ? $user->current_access_token()?->expires_at : null;
        $seconds = self::MAX_SECONDS;

        if (!empty($expires)) {
            $expires = $expires instanceof \DateTimeInterface ? $expires->getTimestamp() : (int) strtotime((string) $expires);
            $seconds = min($seconds, $expires - time());
        }

        self::json(200, websocket::credentials([$user], $seconds));
    }

    private static function session_credentials(): void
    {
        $users = array_values(array_filter(array_map(auth::user(...), auth::guards())));

        if ($users === []) {
            self::json(401, ['message' => 'Entre na sua conta para receber notificações.']);

            return;
        }

        $seconds = min(self::MAX_SECONDS, session::remaining_seconds() ?? self::MAX_SECONDS);

        self::json(200, websocket::credentials($users, $seconds));
    }

    /** The same file as @mucrm/websocket, turned on by itself at the end. */
    private static function client(): void
    {
        self::headers(200, 'text/javascript; charset=utf-8', 'public, max-age=31536000, immutable');

        echo self::source() . "\nstart(new URL('../_websocket', import.meta.url).href)\n";
    }

    private static function source(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/resources/js/websocket.js');
    }

    /** @param array<string, mixed> $body */
    private static function json(int $code, array $body): void
    {
        self::headers($code, 'application/json; charset=utf-8', 'no-store');

        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function headers(int $code, string $type, string $cache): void
    {
        status::send($code);
        headers::set('Content-Type: ' . $type);
        headers::set('Cache-Control: ' . $cache);
    }
}
