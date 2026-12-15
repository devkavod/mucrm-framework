<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\security_headers as headers;

/**
 * Puts the security headers (HSTS, nosniff, and optional CSP) on every
 * response. CSP is sent only when `security.headers.csp.enabled` is true.
 * Already in the kernel; the app does not need to register it.
 *
 *   // optional on routes, if you drop the global one:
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
