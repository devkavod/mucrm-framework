<?php

namespace MUCRM\engine\support;

/**
 * The visitor's session, and the CSRF token: a secret in each form that proves it came from
 * this site.
 * Reads and writes PHP's $_SESSION.
 */
class session
{
    private static bool $xsrf_shared = false;

    /** Why the session was ended on this request ('idle' or 'absolute'), or null. */
    private static ?string $expired = null;

    /**
     * Starts the session with safe cookie settings and creates the CSRF token.
     *
     * With system.session.idle_minutes (idle time) or absolute_minutes (maximum
     * time since it started), a session past its limit is cleared here: the user leaves
     * every guard and session::expired() says why.
     */
    public static function start(): void
    {
        $terminal = PHP_SAPI === 'cli' && session_status() === PHP_SESSION_NONE && headers_sent();

        if (\MUCRM\engine\core\kernel::running_in_process() || $terminal) {
            // In feature tests, and in a command that already wrote on the screen, there is no
            // browser, so no cookie and no session file: the session is just the $_SESSION array.
            if (!isset($_SESSION) || !is_array($_SESSION)) {
                $_SESSION = [];
            }

            self::enforce_lifetime();
        } elseif (session_status() === PHP_SESSION_NONE) {
            // Must come first: the Redis driver reads gc_maxlifetime when it is created.
            self::configure_lifetime();
            self::configure_driver();

            // httponly: JavaScript cannot read the cookie. samesite: other sites cannot send it in a form.
            session_start([
                'cookie_httponly'  => true,
                'cookie_secure'    => \MUCRM\engine\http\trusted_proxy::is_secure(),
                'cookie_samesite'  => 'Lax',
                'use_only_cookies' => true,
                'use_strict_mode'  => true,
            ]);

            self::enforce_lifetime();
        }

        // CSRF token of the forms. An old session may have it under the name _csrf_token.
        if (!self::has('_token')) {
            $legacy = self::get('_csrf_token');

            self::set('_token', is_string($legacy) && $legacy !== ''
                ? $legacy
                : bin2hex(random_bytes(32)));
        }

        if (self::has('_csrf_token')) {
            self::forget('_csrf_token');
        }

        self::share_xsrf_cookie();
    }

    /**
     * Stores a value in the session.
     *
     * @param string $key Name of the value.
     * @param mixed $value Value to store.
     */
    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    /**
     * Reads a value from the session.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    /**
     * Tells whether the session has this value.
     */
    public static function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    /**
     * Removes a value from the session.
     */
    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /**
     * Returns the CSRF token, and creates it if there is none.
     *
     * @return string
     */
    public static function token(): string
    {
        if (!self::has('_token')) {
            self::set('_token', bin2hex(random_bytes(32)));
        }

        return (string) self::get('_token', '');
    }

    /**
     * Tells whether the CSRF token is the one in the session. hash_equals() always takes the same
     * time, so nobody can guess the token by measuring the answer.
     */
    public static function validate_token(?string $token): bool
    {
        $token = trim((string) $token);

        if ($token === '') {
            return false;
        }

        return hash_equals(self::token(), $token);
    }

    /**
     * Changes the session id and the CSRF token. Must be called after login: if someone made the
     * visitor use an id they already knew, that id stops working (session fixation attack).
     */
    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        self::use_token(bin2hex(random_bytes(32)));
    }

    /** Replaces the CSRF token and sends it again in the XSRF-TOKEN cookie. */
    public static function use_token(string $token): void
    {
        self::set('_token', $token);
        self::$xsrf_shared = false;
        self::share_xsrf_cookie();
    }

    /** Cookie path: the site's folder, so two sites on the same domain do not share cookies. */
    public static function cookie_path(): string
    {
        if (class_exists(url_manager::class)) {
            $basePath = parse_url(url_manager::get_base_url(), PHP_URL_PATH);

            if (is_string($basePath) && $basePath !== '' && $basePath !== '/') {
                return rtrim($basePath, '/') . '/';
            }
        }

        return '/';
    }

    /**
     * Sends the CSRF token in a cookie, for JavaScript (Fetch/Alpine) to send back in the
     * X-XSRF-TOKEN header. The cookie is not HttpOnly because JavaScript has to read it.
     */
    private static function share_xsrf_cookie(): void
    {
        $cli = PHP_SAPI === 'cli' && !\MUCRM\engine\core\kernel::running_in_process();

        if (self::$xsrf_shared || $cli || \MUCRM\engine\http\headers::sent()) {
            return;
        }

        self::$xsrf_shared = true;

        \MUCRM\engine\http\headers::cookie('XSRF-TOKEN', self::token(), [
            'expires'  => 0,
            'path'     => self::cookie_path(),
            'secure'   => \MUCRM\engine\http\trusted_proxy::is_secure(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Returns the time limits in minutes: [without use, since it started]. 0 = no limit.
     *
     * @return array{0: int, 1: int}
     */
    public static function limits(): array
    {
        if (!function_exists('config')) {
            return [0, 0];
        }

        return [
            max(0, (int) (config('system.session.idle_minutes') ?: 0)),
            max(0, (int) (config('system.session.absolute_minutes') ?: 0)),
        ];
    }

    /**
     * Tells whether the session passed a time limit: 'idle' (more than $idle minutes without
     * use), 'absolute' (open for more than $absolute minutes), or null. A new session, with no
     * times written yet, does not expire.
     *
     * @param array<string, mixed> $session
     */
    public static function lifetime_exceeded(array $session, int $now, int $idle, int $absolute): ?string
    {
        $started = isset($session['__started_at']) ? (int) $session['__started_at'] : null;
        $last    = isset($session['__last_activity']) ? (int) $session['__last_activity'] : null;

        if ($absolute > 0 && $started !== null && $now - $started > $absolute * 60) {
            return 'absolute';
        }

        if ($idle > 0 && $last !== null && $now - $last > $idle * 60) {
            return 'idle';
        }

        return null;
    }

    /**
     * Checks the time limits and writes down that the session is in use now. When a limit was
     * passed, clears the data, changes the id, and returns the reason. start() calls it; it is
     * public because of the tests.
     */
    public static function enforce_lifetime(?int $now = null): ?string
    {
        $now              = $now ?? time();
        [$idle, $absolute] = self::limits();

        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }

        $reason = self::lifetime_exceeded($_SESSION, $now, $idle, $absolute);

        if ($reason !== null) {
            $_SESSION = [];

            if (session_status() === PHP_SESSION_ACTIVE && !\MUCRM\engine\http\headers::sent()) {
                session_regenerate_id(true);
            }

            self::$expired = $reason;
        }

        $_SESSION['__started_at'] ??= $now;

        // When the page only renews its WebSocket token, nobody is using the site: do not count it.
        if (!isset($_SESSION['__last_activity']) || !\MUCRM\engine\websocket\endpoint::is_token_request()) {
            $_SESSION['__last_activity'] = $now;
        }

        return $reason;
    }

    /**
     * Tells how many seconds are left until the session ends if nobody uses it. null = no limit.
     */
    public static function remaining_seconds(?int $now = null): ?int
    {
        $now               = $now ?? time();
        [$idle, $absolute] = self::limits();
        $left              = [];

        if ($idle > 0) {
            $left[] = (int) self::get('__last_activity', $now) + $idle * 60 - $now;
        }

        if ($absolute > 0) {
            $left[] = (int) self::get('__started_at', $now) + $absolute * 60 - $now;
        }

        return $left === [] ? null : max(0, min($left));
    }

    /**
     * Tells whether the session was ended in this request because of time: 'idle', 'absolute', or null.
     * Useful for a notice such as "Your session expired from inactivity. Sign in again."
     */
    public static function expired(): ?string
    {
        return self::$expired;
    }

    /** For tests: forgets why the session of the previous request ended. */
    public static function reset_expired(): void
    {
        self::$expired = null;
    }

    /**
     * For feature tests: forgets what belongs to a single request (whether the XSRF-TOKEN cookie
     * was sent and why the session ended). The $_SESSION data stays.
     */
    public static function forget_request_state(): void
    {
        self::$expired     = null;
        self::$xsrf_shared = false;
    }

    /**
     * Makes PHP (or Redis) keep the session at least as long as the limits. Without this, PHP
     * deletes a session after 24 minutes without use.
     */
    private static function configure_lifetime(): void
    {
        [$idle, $absolute] = self::limits();
        $needed            = max($idle, $absolute) * 60;

        if ($needed > (int) ini_get('session.gc_maxlifetime')) {
            ini_set('session.gc_maxlifetime', (string) $needed);
        }
    }

    /**
     * Chooses where the sessions are kept: PHP files (native, the default) or redis (system.session.driver).
     */
    private static function configure_driver(): void
    {
        $driver = 'native';

        if (function_exists('config')) {
            $configured = config('system.session.driver');

            if (is_string($configured) && $configured !== '') {
                $driver = strtolower($configured);
            }
        }

        if ($driver !== 'redis') {
            return;
        }

        $connection = 'default';

        if (function_exists('config')) {
            $name = config('system.session.redis');

            if (is_string($name) && $name !== '') {
                $connection = $name;
            } else {
                $name = config('system.session.connection');

                if (is_string($name) && $name !== '') {
                    $connection = $name;
                }
            }
        }

        session_set_save_handler(new redis_session_handler($connection), true);
    }

    /**
     * Ends the session and deletes its data.
     */
    public static function destroy(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        unset($_SESSION);
    }

    /**
     * Returns a value stored with request()->with() and removes it, so it is read only once.
     *
     * @return mixed null when it does not exist.
     */
    public static function flash(string $key)
    {
        $data = $_SESSION['__flash__with__data'][$key] ?? null;

        if (isset($_SESSION['__flash__with__data'][$key])) {
            unset($_SESSION['__flash__with__data'][$key]);
        }

        return $data;
    }
}
