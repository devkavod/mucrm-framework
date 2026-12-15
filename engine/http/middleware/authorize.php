<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\permissions;

/**
 * Middleware can:{permission}: only callers with that permission from app/permissions.php.
 * It ships with the framework; you do not create it.
 *
 *   uri::group(['middleware' => ['admin', 'can:product.manage']], function () { ... });
 *   uri::get('/reports', [reports_handler::class, 'index'])->middleware('can:reports.view');
 *
 * Without the permission: 403 (JSON { message } on API/JSON, the 403 error page on the site).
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
