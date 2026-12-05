<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\api_allowlist;

/**
 * Libera /api/* apenas para os IPs e domínios de auth.allowed (config/auth.php).
 *
 * Aplicado automaticamente pelo router em /api/* (não declare na rota). Aceita IPs,
 * faixas CIDR, origens ('https://app.exemplo.com'), domínios (inclusive
 * '*.exemplo.com') e ['*'] para liberar tudo.
 * Origem não autorizada recebe 403 em JSON.
 */
class ensure_api_allowed extends middleware
{
    /**
     * @return bool true se a origem é permitida; caso contrário responde 403 e encerra.
     */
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
