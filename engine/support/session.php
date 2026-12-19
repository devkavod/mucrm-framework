<?php

namespace MUCRM\engine\support;

/**
 * Manages the user's session state and CSRF protection.
 * A small interface over the $_SESSION superglobal.
 */
class session
{
    private static bool $xsrf_shared = false;

    /** Why the session was ended on this request ('idle' or 'absolute'), or null. */
    private static ?string $expired = null;

    /**
     * Starts the session with security flags and generates the CSRF token.
     *
     * With system.session.idle_minutes (idle time) or absolute_minutes (maximum
     * time since login), a session past its limit is cleared here: the user leaves
     * every guard and session::expired() says why.
     */
    public static function start(): void
    {
        if (\MUCRM\engine\core\kernel::running_in_process()) {
            // Feature test: the session is the $_SESSION array, kept by test_case
            // from one request to the next (CLI has no cookie and no session file).
            if (!isset($_SESSION) || !is_array($_SESSION)) {
                $_SESSION = [];
            }

            self::enforce_lifetime();
        } elseif (session_status() === PHP_SESSION_NONE) {
            // Before the driver: Redis reads the TTL from gc_maxlifetime when it is created.
            self::configure_lifetime();
            self::configure_driver();

            // Session cookie security settings
            session_start([
                'cookie_httponly'  => true,
                'cookie_secure'    => \MUCRM\engine\http\trusted_proxy::is_secure(),
                'cookie_samesite'  => 'Lax',
                'use_only_cookies' => true,
                'use_strict_mode'  => true,
            ]);

            self::enforce_lifetime();
        }

        // Unique CSRF token for forms (compatible with the legacy _csrf_token)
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
     * Sets a value on the session.
     *
     * @param string $key Identifying key.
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
     * Whether a key exists.
     */
    public static function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    /**
     * Removes an item from the session.
     */
    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /**
     * Returns the current CSRF token.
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

    /** Checks the CSRF token against the session (constant-time comparison). */
    public static function validate_token(?string $token): bool
    {
        $token = trim((string) $token);

        if ($token === '') {
            return false;
        }

        return hash_equals(self::token(), $token);
    }

    /**
     * Regenerates the session id and the CSRF token.
     * Needed to prevent session fixation after login.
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
     * Cookie read by JavaScript (Fetch/Alpine) and sent back as X-XSRF-TOKEN.
     * It is not HttpOnly: the client has to read the value.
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
     * Session times in minutes: [idle, absolute]. 0 = no limit.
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
     * Has the session run out of time? 'idle' (idle for more than $idle minutes), 'absolute'
     * (open for more than $absolute minutes), or null. A session with no marks (a new one) does not expire.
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
     * Checks the open session's times and marks activity. When it has expired: clears the data,
     * changes the id, and returns the reason. Called by start(); public for tests.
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

        // The page renewing its WebSocket token is not someone using the site.
        if (!isset($_SESSION['__last_activity']) || !\MUCRM\engine\websocket\endpoint::is_token_request()) {
            $_SESSION['__last_activity'] = $now;
        }

        return $reason;
    }

    /**
     * Seconds until this session ends if nobody uses it again; null = no limit configured.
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
     * Was this request's session ended because of time? 'idle', 'absolute', or null.
     * Useful for a notice such as "Your session expired from inactivity. Sign in again."
     */
    public static function expired(): ?string
    {
        return self::$expired;
    }

    /** Tests: forgets the expiry reason from the previous request. */
    public static function reset_expired(): void
    {
        self::$expired = null;
    }

    /**
     * Feature tests: forgets what belongs to a single request (the XSRF-TOKEN cookie already
     * sent and the expiry reason). The $_SESSION data stays.
     */
    public static function forget_request_state(): void
    {
        self::$expired     = null;
        self::$xsrf_shared = false;
    }

    /**
     * With times configured, PHP (and the Redis TTL) keeps the session at least that
     * long; otherwise the garbage collector would delete it sooner (PHP's default: 24 minutes).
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
     * Session driver: native (default) or redis (system.session.driver).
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
     * Destroys all session data and clears the superglobal.
     */
    public static function destroy(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        unset($_SESSION);
    }

    /**
     * Reads and removes a flash value from the session.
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
