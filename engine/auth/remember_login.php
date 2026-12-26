<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\core\kernel;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\http\headers;
use MUCRM\engine\http\trusted_proxy;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\log;
use MUCRM\engine\support\session;

/**
 * "Stay signed in": when the session expires, the device cookie signs the user in again.
 *
 *   auth::attempt($credentials, remember: true);
 *   auth::login($user, 'user', remember: true);
 *
 * The days count from the last use, so whoever keeps using the site stays signed in. It ends on
 * auth::logout(), when the password changes, when two-factor login is turned on, after the days
 * below with no use, or past system.session.absolute_minutes since the login.
 *
 * Table remember_tokens, one row per device, with only the hash of the cookie's secret;
 * make:auth creates the migration (existing projects: php mucrm publish:remember). Without the
 * table, the login works and simply lasts as long as the session.
 *
 * config/auth.php:
 *   'remember' => [
 *       'table'  => 'remember_tokens',
 *       'days'   => 30,                 // 0 turns it off
 *       'cookie' => 'mucrm_remember',   // prefix; the guard goes at the end
 *   ],
 */
final class remember_login
{
    /** Session key: guard => when to extend the cookie again. */
    private const SESSION_KEY = '__remember';

    /** While the session is in use, the cookie is extended once a day. */
    private const RENEW_SECONDS = 86400;

    /** Reads at most this many remember cookies per request; more than that is not a normal browser. */
    private const MAX_GUARDS = 5;

    /** Table that stores the remembered devices. */
    public static function table(): string
    {
        $table = (string) (config('auth.remember.table') ?: 'remember_tokens');

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            throw new \InvalidArgumentException("Nome de tabela inválido: [{$table}].");
        }

        return $table;
    }

    /** Days a device stays remembered without being used (0 = off). */
    public static function days(): int
    {
        $configured = config('auth.remember.days');

        return $configured === null ? 30 : max(0, (int) $configured);
    }

    /** Cookie name for the guard. */
    public static function cookie_name(string $guard = 'user'): string
    {
        return self::cookie_prefix() . $guard;
    }

    /** Is this device remembered on the guard? (the cookie came with the request) */
    public static function remembered(string $guard = 'user'): bool
    {
        return self::cookie($guard) !== null;
    }

    /**
     * Remembers this device. Called by auth::login() and auth::attempt(). A failure (no
     * table, for example) goes to the log and does not block the login.
     */
    public static function remember(object $user, string $guard = 'user', ?int $now = null): bool
    {
        self::forget($guard);

        if (self::days() === 0 || preg_match('/^[A-Za-z0-9_-]{1,50}$/D', $guard) !== 1 || !self::can_send_cookies()) {
            return false;
        }

        $now      = $now ?? time();
        $selector = bin2hex(random_bytes(12));
        $secret   = bin2hex(random_bytes(32));

        try {
            self::prune($now);
            self::run(
                'INSERT INTO ' . self::table() . ' (guard, user_id, selector, token, password_mark, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$guard, (string) $user->{$user->get_primary_key()}, $selector, self::hash_secret($secret), self::mark($user), self::deadline($now), self::date($now)]
            );
        } catch (\Throwable $e) {
            log::warning('O login não foi lembrado neste aparelho. Falta a tabela? Rode php mucrm publish:remember e php mucrm migrate. ' . $e->getMessage());

            return false;
        }

        self::send_cookie($guard, $selector . '.' . $secret, $now);
        $_SESSION[self::SESSION_KEY][$guard] = $now + self::RENEW_SECONDS;
        session::use_token(self::csrf_token($secret));

        return true;
    }

    /**
     * Signs in again on every guard that this device remembers and whose session ended. The kernel
     * calls it before the router, because the CSRF check runs before the middleware.
     */
    public static function resume(?int $now = null): void
    {
        $now    = $now ?? time();
        $tokens = [];

        foreach (self::cookies() as $guard => [$selector, $secret]) {
            $signedIn = isset($_SESSION[$guard . '_id']);

            if ($signedIn && (int) ($_SESSION[self::SESSION_KEY][$guard] ?? 0) > $now) {
                continue;
            }

            try {
                $row  = self::valid_row($guard, $selector, $secret, $now);
                $user = $row === null ? null : auth::model()::find($row['user_id']);

                if (
                    !is_object($user)
                    || !hash_equals((string) $row['password_mark'], self::mark($user))
                    || ($signedIn && (string) $_SESSION[$guard . '_id'] !== (string) $row['user_id'])
                ) {
                    self::forget($guard);

                    continue;
                }

                self::run('UPDATE ' . self::table() . ' SET expires_at = ? WHERE selector = ?', [self::deadline($now), $selector]);
            } catch (\Throwable $e) {
                // The database is down: the visitor continues as a guest, and the cookie still works later.
                log::warning('Não foi possível refazer o login lembrado: ' . $e->getMessage());

                continue;
            }

            if (!$signedIn) {
                auth::open_session($user, $guard);
                session::reset_expired();
                // The maximum session time counts from the original login, not from now.
                $_SESSION['__started_at'] = (int) strtotime((string) $row['created_at']);
                $tokens[]                 = self::csrf_token($secret);
            }

            self::send_cookie($guard, $selector . '.' . $secret, $now);
            $_SESSION[self::SESSION_KEY][$guard] = $now + self::RENEW_SECONDS;
        }

        if ($tokens !== []) {
            // With several guards, the page already open has the CSRF token of only one of them.
            $page = $_COOKIE['XSRF-TOKEN'] ?? null;
            session::use_token(in_array($page, $tokens, true) ? $page : end($tokens));
        }
    }

    /** Forgets this device on the guard. Called by auth::logout(). */
    public static function forget(string $guard = 'user'): void
    {
        unset($_SESSION[self::SESSION_KEY][$guard]);

        $cookie = self::cookie($guard);

        if ($cookie === null) {
            return;
        }

        self::send_cookie($guard, '', 0);

        try {
            self::run('DELETE FROM ' . self::table() . ' WHERE selector = ?', [$cookie[0]]);
        } catch (\Throwable $e) {
            log::warning('O login lembrado não foi apagado do banco: ' . $e->getMessage());
        }
    }

    /**
     * Deletes the devices past the deadline. Returns how many. Every remembered login
     * already calls it.
     */
    public static function prune(?int $now = null): int
    {
        return (int) self::run('DELETE FROM ' . self::table() . ' WHERE expires_at < ?', [self::date($now ?? time())])->rowCount();
    }

    /** @return array<string, mixed>|null */
    private static function valid_row(string $guard, string $selector, string $secret, int $now): ?array
    {
        $row = self::run(
            'SELECT user_id, token, password_mark, expires_at, created_at FROM ' . self::table() . ' WHERE selector = ? AND guard = ?',
            [$selector, $guard]
        )->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row) || !hash_equals((string) $row['token'], self::hash_secret($secret)) || strtotime((string) $row['expires_at']) < $now) {
            return null;
        }

        $absolute = session::limits()[1];

        return $absolute > 0 && $now - (int) strtotime((string) $row['created_at']) > $absolute * 60 ? null : $row;
    }

    /**
     * Text that changes when the password or the two-factor secret changes. When it does not match
     * the saved one, the device is no longer remembered.
     */
    private static function mark(object $user): string
    {
        $mark = auth::password_fingerprint($user);

        return two_factor::enabled($user) ? hash('sha256', $mark . '|' . $user->two_factor_secret) : $mark;
    }

    /**
     * The CSRF token is made from the cookie's secret, so the new session gets the same token and
     * the page that was already open can still submit its form.
     */
    private static function csrf_token(string $secret): string
    {
        return hash_hmac('sha256', 'csrf', $secret);
    }

    private static function hash_secret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** @return array<string, array{0: string, 1: string}> guard => [selector, secret] */
    private static function cookies(): array
    {
        $prefix = self::cookie_prefix();
        $found  = [];

        foreach (array_keys($_COOKIE) as $name) {
            $name = (string) $name;

            if (count($found) < self::MAX_GUARDS && str_starts_with($name, $prefix)) {
                $guard  = substr($name, strlen($prefix));
                $cookie = self::cookie($guard);

                if ($cookie !== null) {
                    $found[$guard] = $cookie;
                }
            }
        }

        return $found;
    }

    /** @return array{0: string, 1: string}|null */
    private static function cookie(string $guard): ?array
    {
        $value = $_COOKIE[self::cookie_name($guard)] ?? null;

        return is_string($value) && preg_match('/^([a-f0-9]{24})\.([a-f0-9]{64})$/D', $value, $match) === 1
            ? [$match[1], $match[2]]
            : null;
    }

    private static function cookie_prefix(): string
    {
        return (string) (config('auth.remember.cookie') ?: 'mucrm_remember') . '_';
    }

    private static function send_cookie(string $guard, string $value, int $now): void
    {
        $name = self::cookie_name($guard);

        if (self::can_send_cookies()) {
            headers::cookie($name, $value, [
                'expires'  => $value === '' ? 1 : $now + self::days() * 86400,
                'path'     => session::cookie_path(),
                'secure'   => trusted_proxy::is_secure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        if ($value === '') {
            unset($_COOKIE[$name]);
        } else {
            $_COOKIE[$name] = $value;
        }
    }

    private static function can_send_cookies(): bool
    {
        return (PHP_SAPI !== 'cli' || kernel::running_in_process()) && !headers::sent();
    }

    private static function deadline(int $now): string
    {
        return self::date($now + self::days() * 86400);
    }

    private static function date(int $time): string
    {
        return date('Y-m-d H:i:s', $time);
    }

    /** @param list<string> $bindings */
    private static function run(string $sql, array $bindings): object
    {
        $statement = container::get('db')->prepare($sql);
        $statement->execute($bindings);

        return $statement;
    }
}
