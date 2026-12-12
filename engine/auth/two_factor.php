<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\session;

/**
 * Segundo fator (TOTP) na pipeline do guard.
 * Senha aceita com 2FA ligado não cria sessão — só o challenge.
 *
 *   if (!auth::attempt($creds) && two_factor::pending()) {
 *       // redirecionar para o formulário do código
 *   }
 *   two_factor::confirm($code);
 */
final class two_factor
{
    private const SESSION_KEY = '__auth_2fa_pending';

    /**
     * Conta com segredo confirmado (two_factor_secret + two_factor_confirmed_at).
     */
    public static function enabled(object $user): bool
    {
        $secret = $user->two_factor_secret ?? null;
        $confirmed = $user->two_factor_confirmed_at ?? null;

        return is_string($secret) && $secret !== '' && $confirmed !== null && $confirmed !== '';
    }

    public static function challenge(object $user, string $guard = 'user'): void
    {
        session::start();

        $pk = method_exists($user, 'get_primary_key') ? $user->get_primary_key() : 'id';
        $id = $user->{$pk} ?? $user->id ?? null;

        if ($id === null) {
            return;
        }

        $_SESSION[self::SESSION_KEY][$guard] = (string) $id;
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
        unset($_SESSION[self::SESSION_KEY][$guard]);
    }

    /**
     * Confirma o código TOTP e, se ok, faz login do usuário pendente.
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

        self::clear($guard);
        auth::login($user, $guard);

        return true;
    }
}
