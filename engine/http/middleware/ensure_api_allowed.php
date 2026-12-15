<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\api_allowlist;

/**
 * Allows /api/* only for the IPs and domains in auth.allowed (config/auth.php).
 *
 * Applied automatically by the router on /api/* (do not declare it on the route).
 * Accepts IPs, CIDR ranges, origins ('https://app.example.com'), domains (including
 * '*.example.com'), and ['*'] to allow everyone.
 * An unauthorized origin gets 403 as JSON.
 */
class ensure_api_allowed extends middleware
{
    /**
     * @return bool true when the origin is allowed; otherwise answers 403 and stops.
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
