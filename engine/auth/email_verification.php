<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\to_url;

/**
 * Verificação de e-mail: um link assinado (URL assinada, com prazo) que marca a coluna
 * email_verified_at do usuário.
 *
 *   // no cadastro:
 *   mailer::queue($user->email, new verify_email_mail($user, email_verification::url($user)));
 *
 *   // GET /email/verificar/{id}/{hash}, com o middleware 'signed':
 *   email_verification::verify($user, $hash);
 *
 *   // rotas que exigem e-mail confirmado:
 *   uri::group(['middleware' => ['auth:user', 'verified']], function () { ... });
 *
 * O {hash} é o SHA-1 do e-mail: trocar o e-mail da conta invalida um link antigo.
 */
final class email_verification
{
    /** Rota do link (make:auth cria com este nome). */
    public const ROUTE = 'verification.verify';

    /**
     * Link assinado que confirma o e-mail do usuário.
     *
     * @param int $minutes Prazo do link (padrão: config auth.verification.expire, 60).
     */
    public static function url(object $user, ?int $minutes = null): string
    {
        $minutes ??= max(1, (int) (config('auth.verification.expire') ?: 60));

        $key = method_exists($user, 'get_primary_key') ? $user->get_primary_key() : 'id';

        return (new to_url(self::ROUTE, [
            'id'   => $user->{$key},
            'hash' => self::hash_for($user),
        ]))->signed($minutes);
    }

    /**
     * Confere o hash do link e marca o e-mail como verificado. false se o hash não for o
     * do e-mail atual da conta. Já verificado: true, sem gravar de novo.
     */
    public static function verify(object $user, string $hash): bool
    {
        if (!hash_equals(self::hash_for($user), $hash)) {
            return false;
        }

        if (self::is_verified($user)) {
            return true;
        }

        // Fora do $fillable de propósito: ninguém confirma o e-mail por formulário.
        auth::force_fill($user, ['email_verified_at' => date('Y-m-d H:i:s')]);
        $user->save();

        return true;
    }

    /** O usuário já confirmou o e-mail? */
    public static function is_verified(?object $user): bool
    {
        if ($user === null) {
            return false;
        }

        $value = $user->email_verified_at ?? null;

        return $value !== null && $value !== '' && $value !== '0000-00-00 00:00:00';
    }

    /** Parte {hash} do link: SHA-1 do e-mail em minúsculas. */
    public static function hash_for(object $user): string
    {
        return sha1(mb_strtolower(trim((string) ($user->email ?? ''))));
    }
}
