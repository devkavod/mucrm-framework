<?php

namespace MUCRM\engine\support\auth;

use MUCRM\engine\auth\oidc_identity;
use MUCRM\engine\auth\remember_login;
use MUCRM\engine\auth\two_factor;
use MUCRM\engine\support\hash;
use MUCRM\engine\support\session;
use MUCRM\engine\websocket\websocket;

/**
 * Authenticates users and administrators in the MUCRM framework.
 * Uses guards so more than one session can be open at the same time.
 *
 * It does not preload relations: that belongs to the model (lazy) or to app code.
 */
class auth
{
    /**
     * Cache of the authenticated user, so the same request does not instantiate them more than once.
     *
     * @var object[]
     */
    protected static array $cachedUsers = [];

    /** Session key that holds the logged-in guards. */
    private const GUARDS = '__auth_guards';

    /**
     * Login user model: app/shared/models/user.php. Another model only when the
     * app asks for it: 'model' => \MUCRM\shared\models\admin::class in config/auth.php.
     *
     * @return class-string
     */
    public static function model(): string
    {
        return (string) (config('auth.model') ?: \MUCRM\shared\models\user::class);
    }

    /**
     * Starts the session with the same security flags as session::start().
     */
    public static function init()
    {
        session::start();
    }

    /**
     * Authenticates a user on the session.
     *
     * @param object $user User model instance.
     * @param string $guard Session prefix (for example 'user', 'admin').
     * @param bool $remember "Stay signed in": see auth\remember_login.
     */
    public static function login(object $user, string $guard = 'user', bool $remember = false)
    {
        self::open_session($user, $guard);

        // Without it, a cookie left by another login must not come back later.
        $remember ? remember_login::remember($user, $guard) : remember_login::forget($guard);
    }

    /**
     * Opens the guard's session, with no change to the remembered device.
     *
     * @internal Use login().
     */
    public static function open_session(object $user, string $guard = 'user'): void
    {
        self::init();

        // Read the value: if the primary key is 'username', this stores 'maria.silva'.
        $primaryKeyName = $user->get_primary_key();
        $_SESSION[$guard . '_id'] = $user->{$primaryKeyName};

        // Do not persist the full to_array() (hashes and tokens could leak into session storage).
        unset($_SESSION[$guard . '_attributes']);

        // Password mark: if it changes somewhere else, this session drops (see user()).
        $_SESSION[$guard . '_password'] = self::password_fingerprint($user);

        $guards = is_array($_SESSION[self::GUARDS] ?? null) ? $_SESSION[self::GUARDS] : [];
        $_SESSION[self::GUARDS] = array_values(array_unique([...$guards, $guard]));

        session::regenerate();

        self::$cachedUsers[$guard] = $user;
    }

    /**
     * Guards logged in on this session (for example ['user', 'admin']). Inertia uses this list
     * to send page.props.auth without the app configuring anything.
     *
     * @return list<string>
     */
    public static function guards(): array
    {
        $guards = is_array($_SESSION[self::GUARDS] ?? null) ? $_SESSION[self::GUARDS] : [];

        // Sessions opened before this list existed.
        if (isset($_SESSION['user_id'])) {
            $guards[] = 'user';
        }

        return array_values(array_filter(
            array_unique(array_map('strval', $guards)),
            static fn (string $guard) => isset($_SESSION[$guard . '_id'])
        ));
    }

    /**
     * Returns the authenticated user instance.
     *
     * @param string $guard The session prefix.
     *
     * @return \MUCRM\shared\models\user|null
     */
    public static function user(string $guard = 'user')
    {
        self::init();

        if (isset(self::$cachedUsers[$guard])) {
            return self::$cachedUsers[$guard];
        }

        if (!isset($_SESSION[$guard . '_id'])) {
            return null;
        }

        $user = self::model()::find($_SESSION[$guard . '_id']);

        if (!$user) {
            unset($_SESSION[$guard . '_id'], $_SESSION[$guard . '_attributes'], $_SESSION[$guard . '_password']);

            return null;
        }

        // The password changed after this login (password recovery, a change on another device,
        // "log out other devices"): this session is no longer valid.
        $fingerprint = self::password_fingerprint($user);
        $stored      = $_SESSION[$guard . '_password'] ?? null;

        if (is_string($stored) && !hash_equals($stored, $fingerprint)) {
            self::forget_guard($guard);

            return null;
        }

        // A session opened before this mark existed: it gets one now.
        if ($stored === null) {
            $_SESSION[$guard . '_password'] = $fingerprint;
        }

        self::$cachedUsers[$guard] = $user;

        return self::$cachedUsers[$guard];
    }

    /**
     * Authenticates by email and password and starts the guard's session.
     *
     *   auth::attempt(['email' => $email, 'password' => $password], remember: true);
     *   auth::attempt($credentials, 'admin');   // a string 2nd argument is the guard
     *
     * @param array{email: string, password: string} $credentials
     * @param bool|string|null $remember "Stay signed in" on this device (30 days from the last
     *                                   use, see auth\remember_login), or the guard name.
     * @param string           $guard    Guard (session prefix).
     * @return bool false when the user does not exist or the password does not match.
     */
    public static function attempt(array $credentials, bool|string|null $remember = null, string $guard = 'user'): bool
    {
        if (!isset($credentials['email'], $credentials['password'])) {
            return false;
        }

        $user = self::model()::query()->where('email', trim($credentials['email']))->first();

        if (!$user || !hash::check((string) $credentials['password'], (string) $user->password)) {
            return false;
        }

        // The hash algorithm or cost changed since the password was stored: rewrite it now,
        // while we have the plaintext. A failure here does not block the login.
        if (hash::needs_rehash((string) $user->password)) {
            try {
                self::force_fill($user, ['password' => hash::make((string) $credentials['password'])]);
                $user->save();
            } catch (\Throwable $e) {
                \MUCRM\engine\support\log::warning('Não foi possível regravar o hash da senha no login: ' . $e->getMessage());
            }
        }

        // When the second argument is a string, it is the guard.
        if (is_string($remember)) {
            $guard = $remember;
            $remember = false;
        }

        $remember ??= false;

        // Password is fine, but 2FA is on: challenge, no session yet.
        if (two_factor::enabled($user)) {
            two_factor::challenge($user, $guard, $remember);

            return false;
        }

        self::login($user, $guard, $remember);

        return true;
    }

    /**
     * Creates a session from an OIDC identity.
     * By default it resolves the user from the id_token email.
     *
     * @param callable(oidc_identity): (?object)|null $resolve
     */
    public static function login_from_oidc(
        oidc_identity $identity,
        ?callable $resolve = null,
        string $guard = 'user',
        bool $remember = false
    ): bool {
        $user = $resolve !== null
            ? $resolve($identity)
            : self::resolve_oidc_user($identity);

        if ($user === null || !is_object($user)) {
            return false;
        }

        if (two_factor::enabled($user)) {
            two_factor::challenge($user, $guard, $remember);

            return false;
        }

        self::login($user, $guard, $remember);

        return true;
    }

    private static function resolve_oidc_user(oidc_identity $identity): ?object
    {
        if ($identity->email === null || $identity->email === '') {
            return null;
        }

        return self::model()::query()->where('email', trim($identity->email))->first();
    }

    /**
     * Whether a user is authenticated on the given guard.
     *
     * @param string $guard The session prefix.
     *
     * @return bool
     */
    public static function check(string $guard = 'user'): bool
    {
        return self::user($guard) !== null;
    }

    /**
     * Removes the user from the session (partial logout) and forgets this device.
     *
     * @param string $guard The session prefix.
     */
    public static function logout(string $guard = 'user')
    {
        self::init();

        $user = websocket::enabled() ? self::user($guard) : null;

        remember_login::forget($guard);
        self::forget_guard($guard);

        session::regenerate();

        // The tabs left open stop receiving this person's notifications.
        if ($user !== null) {
            websocket::refresh($user);
        }
    }

    /**
     * "Log out other devices": checks the current password and rewrites its hash (a new
     * salt). The user's other sessions drop on the next request, on any session driver;
     * this one stays.
     *
     * @return bool false with no login or a wrong password.
     */
    public static function logout_other_devices(string $password, string $guard = 'user'): bool
    {
        $user = self::user($guard);

        if ($user === null || !hash::check($password, (string) $user->password)) {
            return false;
        }

        self::update_password($user, $password, $guard);

        return true;
    }

    /**
     * Changes the user's password (already plaintext; the hash is made here) and keeps this session.
     * Their other sessions drop on the next request.
     *
     *   auth::update_password(auth('user'), $data['new_password']);
     */
    public static function update_password(object $user, string $password, string $guard = 'user'): void
    {
        self::force_fill($user, ['password' => hash::make($password)]);
        $user->save();

        $key = $user->get_primary_key();

        if (isset($_SESSION[$guard . '_id']) && (string) $_SESSION[$guard . '_id'] === (string) $user->{$key}) {
            $_SESSION[$guard . '_password'] = self::password_fingerprint($user);
            self::$cachedUsers[$guard]      = $user;

            // The new password invalidated every remembered device: this one stays.
            if (remember_login::remembered($guard)) {
                remember_login::remember($user, $guard);
            }
        }

        websocket::refresh($user);
    }

    /**
     * Password mark stored on the session: SHA-256 of the stored hash (never the hash itself).
     * A user with no password column (OIDC-only login): an empty mark, nothing to check.
     */
    public static function password_fingerprint(object $user): string
    {
        $hash = (string) ($user->password ?? '');

        return $hash === '' ? '' : hash('sha256', 'mucrm-session|' . $hash);
    }

    /**
     * Writes user attributes even outside the model's $fillable (password, email
     * confirmation date): the caller is the framework, not a form.
     *
     * @param array<string, mixed> $attributes
     */
    public static function force_fill(object $user, array $attributes): void
    {
        if (method_exists($user, 'force_fill')) {
            $user->force_fill($attributes);

            return;
        }

        foreach ($attributes as $key => $value) {
            $user->{$key} = $value;
        }
    }

    /** Tests and workers: forgets the users cached on this request. */
    public static function flush_cache(): void
    {
        self::$cachedUsers = [];
    }

    /** Removes the guard from the session, without changing the session id. */
    private static function forget_guard(string $guard): void
    {
        unset($_SESSION[$guard . '_id'], $_SESSION[$guard . '_attributes'], $_SESSION[$guard . '_password']);

        if (is_array($_SESSION[self::GUARDS] ?? null)) {
            $_SESSION[self::GUARDS] = array_values(array_diff($_SESSION[self::GUARDS], [$guard]));
        }

        unset(self::$cachedUsers[$guard]);
    }
}
