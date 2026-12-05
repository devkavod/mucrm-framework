<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\api_allowlist;

/**
 * Garante que IP / domínio / Origin está na allowlist da API (auth.allowed).
 * Aplicado automaticamente pelo router em /api/* (não declarar na rota).
 * Lista: vários IPs/domínios; aberto: ['*'] (launcher).
 *
 * @package App\mucrm\engine\http\middleware
 */
class ensure_api_allowed extends middleware
{
    public function handle(): bool
    {
        /** @var array<int, string> $allowed */
        $allowed = config('auth.allowed', ['*']);

        if (!is_array($allowed)) {
            $allowed = ['*'];
        }

        $allowlist = new api_allowlist();

        if ($allowlist->allows(request(), $allowed)) {
            return true;
        }

        request()->json([
            'success' => false,
            'code'    => 403,
            'error'   => 'Origem não autorizada.',
        ], 403);
    }
}
