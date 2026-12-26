<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\to_url;

/**
 * Email verification: a signed link (signed URL, with an expiry) that sets the user's
 * email_verified_at column.
 *
 *   // on signup:
 *   mailer::queue($user->email, new verify_email_mail($user, email_verification::url($user)));
 *
 *   // GET /email/verify/{id}/{hash}, with the 'signed' middleware:
 *   email_verification::verify($user, $hash);
 *
 *   // routes that require a confirmed email:
 *   uri::group(['middleware' => ['auth:user', 'verified']], function () { ... });
 *
 * The {hash} is the SHA-1 of the email: changing the account email invalidates an old link.
 */
final class email_verification
{
    /** Route of the link (make:auth creates it with this name). */
    public const ROUTE = 'verification.verify';

    /**
     * Signed link that confirms the user's email.
     *
     * @param int $minutes Link lifetime (default: config auth.verification.expire, 60).
     */
    public static function url(object $user, ?int $minutes = null): string
    {
        \MUCRM\engine\support\url_manager::require_fixed_url('O link de confirmação de e-mail');

        $minutes ??= max(1, (int) (config('auth.verification.expire') ?: 60));

        $key = method_exists($user, 'get_primary_key') ? $user->get_primary_key() : 'id';

        return (new to_url(self::ROUTE, [
            'id'   => $user->{$key},
            'hash' => self::hash_for($user),
        ]))->signed($minutes);
    }

    /**
     * Checks the link hash and marks the email as verified. false when the hash is not
     * the one for the account's current email. Already verified: true, without writing again.
     */
    public static function verify(object $user, string $hash): bool
    {
        if (!hash_equals(self::hash_for($user), $hash)) {
            return false;
        }

        if (self::is_verified($user)) {
            return true;
        }

        // email_verified_at is not in $fillable on purpose: nobody confirms the email through a form.
        auth::force_fill($user, ['email_verified_at' => date('Y-m-d H:i:s')]);
        $user->save();

        return true;
    }

    /** Has the user already confirmed the email? */
    public static function is_verified(?object $user): bool
    {
        if ($user === null) {
            return false;
        }

        $value = $user->email_verified_at ?? null;

        return $value !== null && $value !== '' && $value !== '0000-00-00 00:00:00';
    }

    /** The {hash} part of the link: SHA-1 of the email in lowercase. */
    public static function hash_for(object $user): string
    {
        return sha1(mb_strtolower(trim((string) ($user->email ?? ''))));
    }
}
