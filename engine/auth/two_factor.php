<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\session;

/**
 * Second factor (TOTP) in the guard pipeline.
 * A password that passes with 2FA on does not create a session — only the challenge.
 *
 *   if (!auth::attempt($creds) && two_factor::pending()) {
 *       // redirect to the code form
 *   }
 *   two_factor::confirm($code);
 */
final class two_factor
{
    private const SESSION_KEY = '__auth_2fa_pending';

    /** "Stay signed in" asked on the password step, for when the code matches. */
    private const REMEMBER_KEY = '__auth_2fa_remember';

    /**
     * Account with a confirmed secret (two_factor_secret + two_factor_confirmed_at).
     */
    public static function enabled(object $user): bool
    {
        $secret = $user->two_factor_secret ?? null;
        $confirmed = $user->two_factor_confirmed_at ?? null;

        return is_string($secret) && $secret !== '' && $confirmed !== null && $confirmed !== '';
    }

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
    }

    public static function pending(string $guard = 'user'): ?string
    {
        session::start();

        $id = $_SESSION[self::SESSION_KEY][$guard] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    public static function clear(string $guard = 'user'): void
    {
        session::start();
        unset($_SESSION[self::SESSION_KEY][$guard], $_SESSION[self::REMEMBER_KEY][$guard]);
    }

    /**
     * Checks the TOTP code and, if it matches, logs in the pending user.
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

        $secret = (string) $user->two_factor_secret;

        if (!totp::verify($secret, $code)) {
            return false;
        }

        $remember = (bool) ($_SESSION[self::REMEMBER_KEY][$guard] ?? false);

        self::clear($guard);
        auth::login($user, $guard, $remember);

        return true;
    }
}
