<?php

namespace MUCRM\engine\support\auth;

use MUCRM\engine\auth\oidc_identity;
use MUCRM\engine\auth\remember_login;
use MUCRM\engine\auth\two_factor;
use MUCRM\engine\support\hash;
use MUCRM\engine\support\session;
use MUCRM\engine\websocket\websocket;

/**
 * Signs users and administrators in and out.
 *
 * A guard is the name of one login. Each guard has its own session data, so 'user' and
 * 'admin' can be signed in at the same time in the same browser.
 *
 * Only the user's own row is loaded. Related data (orders, addresses) is read by the model
 * when it is used.
 */
class auth
{
    /**
     * Users already loaded in this request, by guard, so the database is asked only once.
     *
     * @var object[]
     */
    protected static array $cachedUsers = [];

    /** Session key that holds the logged-in guards. */
    private const GUARDS = '__auth_guards';

    /**
     * Class of the user who signs in: app/shared/models/user.php. To use another model, set
     * 'model' => \MUCRM\shared\models\admin::class in config/auth.php.
     *
     * @return class-string
     */
    public static function model(): string
    {
        return (string) (config('auth.model') ?: \MUCRM\shared\models\user::class);
    }

    /**
     * Starts the session with the same security settings as session::start().
     */
    public static function init()
    {
        session::start();
    }

    /**
     * Signs a user in: writes them to the session.
     *
     * @param object $user User model instance.
     * @param string $guard Name of the login (for example 'user', 'admin').
     * @param bool $remember "Stay signed in": see auth\remember_login.
     */
    public static function login(object $user, string $guard = 'user', bool $remember = false)
    {
        self::open_session($user, $guard);

        // If this login did not ask to stay signed in, delete the cookie of an earlier one that did.
        $remember ? remember_login::remember($user, $guard) : remember_login::forget($guard);
    }

    /**
     * Writes the user to the session, without touching the "stay signed in" cookie.
     *
     * @internal Use login().
     */
    public static function open_session(object $user, string $guard = 'user'): void
    {
        self::init();

        // The value may be a number or text: with 'username' as primary key it is 'maria.silva'.
        $primaryKeyName = $user->get_primary_key();
        $_SESSION[$guard . '_id'] = $user->{$primaryKeyName};

        // Do not keep all the user's data here: it includes the password hash and tokens.
        unset($_SESSION[$guard . '_attributes']);

        // Password mark: if the password changes somewhere else, this session ends (see user()).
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

        // The session has the user id but not the list of guards.
        if (isset($_SESSION['user_id'])) {
            $guards[] = 'user';
        }

        return array_values(array_filter(
            array_unique(array_map('strval', $guards)),
            static fn (string $guard) => isset($_SESSION[$guard . '_id'])
        ));
    }

    /**
     * Returns the signed-in user, or null when nobody is signed in.
     *
     * @param string $guard Name of the login (for example 'user', 'admin').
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

        // A session with no mark yet: it gets one now.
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

        if (!$user || (string) $user->password === '') {
            // A wrong email must take as long as a wrong password: a faster answer would tell that the
            // account does not exist. SHA-256 first because password_hash() refuses some characters.
            hash::make(hash('sha256', (string) $credentials['password']));

            return false;
        }

        if (!hash::check((string) $credentials['password'], (string) $user->password)) {
            return false;
        }

        // The way passwords are stored (algorithm or cost) changed since this one was saved: store it
        // again now, while we have the typed password. A failure here does not block the login.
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

        // The password is right, but the user has two-step login (2FA) on: ask for the code first.
        // Nobody is signed in yet.
        if (two_factor::enabled($user)) {
            two_factor::challenge($user, $guard, $remember);

            return false;
        }

        self::login($user, $guard, $remember);

        return true;
    }

    /**
     * Signs in a user who came from an external login (OIDC: Google, Microsoft Entra ID...).
     *
     * By default the user is found by email, and only when the provider confirmed that email
     * (email_verified). Without this check, anyone could register someone else's address there
     * and sign in here. Some providers (Entra ID) do not send email_verified: for them, give
     * $resolve, a function that finds the user by issuer + subject (the provider and the
     * person's id in it).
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

        $verified = $identity->claims['email_verified'] ?? null;

        if ($verified !== true && $verified !== 'true') {
            \MUCRM\engine\support\log::warning(
                'Login OIDC recusado: o provedor não confirmou o e-mail (email_verified). Passe $resolve em auth::login_from_oidc() para ligar a conta por issuer + sub.',
                ['issuer' => $identity->issuer]
            );

            return null;
        }

        return self::model()::query()->where('email', trim($identity->email))->first();
    }

    /**
     * Tells whether someone is signed in on this guard.
     *
     * @param string $guard Name of the login (for example 'user', 'admin').
     *
     * @return bool
     */
    public static function check(string $guard = 'user'): bool
    {
        return self::user($guard) !== null;
    }

    /**
     * Signs the user out of this guard only and forgets "stay signed in" on this device.
     *
     * @param string $guard Name of the login (for example 'user', 'admin').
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
     * "Log out other devices": checks the current password and stores it again, which gives it a
     * different hash. The user's other sessions end on their next request; this one stays. Works
     * with any session driver.
     *
     * @return bool false when nobody is signed in or the password is wrong.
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
     * Changes the user's password and keeps this session. Give the password as it was typed: it is
     * turned into a hash here.
     * Their other sessions end on the next request, and their API tokens are deleted, except the
     * one used on this request (config auth.revoke_tokens_on_password_change).
     *
     *   auth::update_password(auth('user'), $data['new_password']);
     */
    public static function update_password(object $user, string $password, string $guard = 'user'): void
    {
        self::force_fill($user, ['password' => hash::make($password)]);
        $user->save();
        self::revoke_tokens($user);

        $key = $user->get_primary_key();

        if (isset($_SESSION[$guard . '_id']) && (string) $_SESSION[$guard . '_id'] === (string) $user->{$key}) {
            $_SESSION[$guard . '_password'] = self::password_fingerprint($user);
            self::$cachedUsers[$guard]      = $user;

            // The new password cancelled "stay signed in" on every device: turn it on again for this one.
            if (remember_login::remembered($guard)) {
                remember_login::remember($user, $guard);
            }
        }

        websocket::refresh($user);
    }

    /**
     * After a password change: deletes the user's API tokens, so whoever had the old password
     * does not stay connected. Used by update_password() and password_reset::reset().
     */
    public static function revoke_tokens(object $user): void
    {
        if (!(bool) (config('auth.revoke_tokens_on_password_change') ?? true) || !method_exists($user, 'current_access_token')) {
            return;
        }

        (new \MUCRM\engine\auth\token_manager())->revoke_others($user, $user->current_access_token());
    }

    /**
     * Password mark kept in the session: SHA-256 of the stored hash (never the hash itself). When
     * the password changes, the mark no longer matches. A user with no password (external login
     * only) has an empty mark, and nothing is checked.
     */
    public static function password_fingerprint(object $user): string
    {
        $hash = (string) ($user->password ?? '');

        return $hash === '' ? '' : hash('sha256', 'mucrm-session|' . $hash);
    }

    /**
     * Writes user columns even when they are not in the model's $fillable (password, email
     * confirmation date). It is safe because the values come from the framework, not from a form.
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

    /** For tests and queue workers: forgets the users loaded in this request. */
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
