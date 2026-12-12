<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\security_headers as headers;

/**
 * Garante os cabeçalhos de segurança (CSP, HSTS, frame-ancestors) em toda
 * resposta. Já entra no kernel; não precisa registrar no app.
 *
 *   // opcional nas rotas, se tirar o global:
 *   uri::group(['middleware' => ['security.headers']], function () { ... });
 */
class security_headers extends middleware
{
    protected string $alias = 'security.headers';

    public function handle(): bool
    {
        headers::register();

        return true;
    }
}
