<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\permissions;

/**
 * Middleware can:{permissão}: só deixa passar quem tem a permissão de app/permissions.php.
 * Já vem no framework, não precisa criar.
 *
 *   uri::group(['middleware' => ['admin', 'can:product.manage']], function () { ... });
 *   uri::get('/relatorios', [reports_handler::class, 'index'])->middleware('can:reports.view');
 *
 * Sem a permissão: 403 (JSON { message } em API/JSON, a página de erro 403 no site).
 */
class authorize extends middleware
{
    protected string $alias = 'can';

    public function handle(string $ability = ''): bool
    {
        if ($ability === '') {
            throw new \InvalidArgumentException("Use o middleware com a permissão: 'can:product.edit'.");
        }

        if (permissions::allows($ability)) {
            return true;
        }

        permissions::deny();
    }
}
