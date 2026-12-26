<?php

namespace MUCRM\engine\websocket;

use MUCRM\engine\support\app_key;

/**
 * The pass a browser shows when it connects. It says who the person is, and it is signed with
 * APP_KEY.
 *
 *   {content in base64url}.{HMAC-SHA256 in base64url}
 *
 * It must be used within a minute, and it says until when the connection may stay open (the end
 * of the login). Only the app can create one, so nobody can ask for another person's messages.
 */
final class token
{
    /** Seconds to use the token after it is issued. */
    public const LIFETIME = 60;

    /**
     * @param list<string> $addresses Who is connecting (websocket::address()).
     * @param int          $until     When the server must close the connection (Unix time).
     */
    public static function issue(array $addresses, int $until, ?int $now = null): string
    {
        $content = self::encode(json_encode([
            'to'    => array_values($addresses),
            'exp'   => ($now ?? time()) + self::LIFETIME,
            'until' => $until,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $content . '.' . self::sign($content, app_key::require_current('O WebSocket'));
    }

    /**
     * Content of the token, or null when it was changed by someone or its time is over.
     *
     * @return array{to: list<string>, until: int}|null
     */
    public static function read(string $token, ?int $now = null): ?array
    {
        $now ??= time();
        $parts = explode('.', $token);

        if (count($parts) !== 2 || !self::signed($parts[0], $parts[1])) {
            return null;
        }

        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);

        if (!is_array($data) || (int) ($data['exp'] ?? 0) < $now || (int) ($data['until'] ?? 0) <= $now) {
            return null;
        }

        $addresses = array_values(array_filter((array) ($data['to'] ?? []), 'is_string'));

        return $addresses === [] ? null : ['to' => $addresses, 'until' => (int) $data['until']];
    }

    /** Is the signature right, with the current APP_KEY or with an old one (while it is being changed)? */
    private static function signed(string $content, string $signature): bool
    {
        foreach (app_key::all() as $key) {
            if (hash_equals(self::sign($content, $key), $signature)) {
                return true;
            }
        }

        return false;
    }

    private static function sign(string $content, string $key): string
    {
        return self::encode(hash_hmac('sha256', 'websocket.token|' . $content, $key, true));
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
