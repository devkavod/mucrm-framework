<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\clock;
use MUCRM\engine\support\rate_limiter;
use MUCRM\engine\support\session;

/**
 * Two-factor login: after the password, asks for the 6-digit code of the authenticator app
 * (TOTP). While the code is missing, the user is not logged in; only the pending login is kept
 * in the session.
 *
 *   if (!auth::attempt($creds) && two_factor::pending()) {
 *       // redirect to the code form
 *   }
 *   two_factor::confirm($code);
 *
 * Each code works once, the pending login lasts 10 minutes, and after 5 wrong codes the
 * person starts over from the password (and waits, if the errors go on).
 */
final class two_factor
{
    private const SESSION_KEY = '__auth_2fa_pending';

    /** "Stay signed in" asked on the password step, for when the code matches. */
    private const REMEMBER_KEY = '__auth_2fa_remember';

    /** When the password step passed (Unix seconds). */
    private const STARTED_KEY = '__auth_2fa_started';

    /** How long (seconds) the pending login waits for the code. */
    public const CHALLENGE_SECONDS = 600;

    /** Wrong codes accepted per account in each window of ATTEMPT_SECONDS. */
    public const MAX_ATTEMPTS = 5;

    public const ATTEMPT_SECONDS = 300;

    /**
     * Whether the account has two-factor login on (two_factor_secret and two_factor_confirmed_at filled).
     */
    public static function enabled(object $user): bool
    {
        $secret = $user->two_factor_secret ?? null;
        $confirmed = $user->two_factor_confirmed_at ?? null;

        return is_string($secret) && $secret !== '' && $confirmed !== null && $confirmed !== '';
    }

    /** Records in the session that the password was right and the code is still missing. */
    public static function challenge(object $user, string $guard = 'user', bool $remember = false): void
    {
        session::start();

        $pk = method_exists($user, 'get_primary_key') ? $user->get_primary_key() : 'id';
        $id = $user->{$pk} ?? $user->id ?? null;

        if ($id === null) {
            return;
        }

        $_SESSION[self::SESSION_KEY][$guard]  = (string) $id;
        $_SESSION[self::REMEMBER_KEY][$guard] = $remember;
        $_SESSION[self::STARTED_KEY][$guard]  = clock::now();
    }

    /** Id of the user waiting to type the code, or null when there is none or the time ran out. */
    public static function pending(string $guard = 'user'): ?string
    {
        session::start();

        $id      = $_SESSION[self::SESSION_KEY][$guard] ?? null;
        $started = $_SESSION[self::STARTED_KEY][$guard] ?? null;

        if ($started !== null && clock::now() - (int) $started > self::CHALLENGE_SECONDS) {
            self::clear($guard);

            return null;
        }

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Forgets the pending login. */
    public static function clear(string $guard = 'user'): void
    {
        session::start();
        unset(
            $_SESSION[self::SESSION_KEY][$guard],
            $_SESSION[self::REMEMBER_KEY][$guard],
            $_SESSION[self::STARTED_KEY][$guard]
        );
    }

    /**
     * Checks the code and, if it matches, logs in the user who was waiting.
     *
     * After MAX_ATTEMPTS wrong codes, the next attempt ends the login even with the right code:
     * it returns false and pending() becomes null. Send the person back to the login form.
     */
    public static function confirm(string $code, string $guard = 'user'): bool
    {
        $id = self::pending($guard);

        if ($id === null) {
            return false;
        }

        $user = auth::model()::find($id);

        if (!$user || !self::enabled($user)) {
            self::clear($guard);

            return false;
        }

        $limiter  = new rate_limiter();
        $attempts = '2fa:attempts:' . $guard . ':' . $id;

        // Count the attempt before checking the code: many requests at the same moment get no extra guesses.
        if ($limiter->hit($attempts, self::ATTEMPT_SECONDS) > self::MAX_ATTEMPTS) {
            self::clear($guard);

            return false;
        }

        $step = totp::matching_step((string) $user->two_factor_secret, $code, 1, clock::now());

        // add_seconds saves only when the key does not exist yet, so the same code does not work twice.
        if ($step === null || !cache_manager::store('default')->add_seconds("2fa:used:{$guard}:{$id}:{$step}", 1, 120)) {
            return false;
        }

        $limiter->clear($attempts);

        $remember = (bool) ($_SESSION[self::REMEMBER_KEY][$guard] ?? false);

        self::clear($guard);
        auth::login($user, $guard, $remember);

        return true;
    }
}
