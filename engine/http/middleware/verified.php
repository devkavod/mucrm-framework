<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\email_verification;
use MUCRM\engine\http\status;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\url_manager;

/**
 * Middleware verified: só passa quem confirmou o e-mail (coluna email_verified_at).
 *
 *   uri::group(['middleware' => ['auth:user', 'verified']], function () { ... });
 *   uri::get('/painel', [...])->middleware('verified:admin');   // outro guard
 *
 * Sem e-mail confirmado: no site, vai para a rota 'verification.notice' (a página
 * "confirme seu e-mail" do make:auth); na API ou em pedido JSON, 403. Sem login, deixa
 * para o middleware de autenticação decidir.
 */
class verified extends middleware
{
    protected string $alias = 'verified';

    public function handle(string $guard = 'user'): bool
    {
        $guard = $guard !== '' ? $guard : 'user';
        $user  = auth::user($guard);

        if ($user === null || email_verification::is_verified($user)) {
            return true;
        }

        $path      = url_manager::request_path();
        $wantsJson = $path === '/api' || str_starts_with($path, '/api/')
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
