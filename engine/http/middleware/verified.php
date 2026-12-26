<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\email_verification;
use MUCRM\engine\http\status;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\url_manager;

/**
 * Middleware verified: only callers who confirmed their email (email_verified_at).
 *
 *   uri::group(['middleware' => ['auth:user', 'verified']], function () { ... });
 *   uri::get('/panel', [...])->middleware('verified:admin');   // another guard
 *
 * Without a confirmed email: on the site, redirect to 'verification.notice' (the
 * "confirm your email" page from make:auth); on the API or a JSON request, 403.
 * With nobody logged in, it lets the request through: checking the login is another middleware's job.
 */
class verified extends middleware
{
    protected string $alias = 'verified';

    /** Lets the request through when the user confirmed the email. */
    public function handle(string $guard = 'user'): bool
    {
        $guard = $guard !== '' ? $guard : 'user';
        $user  = auth::user($guard);

        if ($user === null || email_verification::is_verified($user)) {
            return true;
        }

        $wantsJson = url_manager::is_api_path()
            || (function_exists('request') && request()->expects_json());

        if ($wantsJson || !url_manager::has_route('verification.notice')) {
            if (!\MUCRM\engine\http\headers::sent()) {
                status::send(403);
                \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
            }

            echo json_encode(['message' => 'Confirme seu e-mail para continuar.'], JSON_UNESCAPED_UNICODE);

            return false;
        }

        res()->to('verification.notice');
    }
}
