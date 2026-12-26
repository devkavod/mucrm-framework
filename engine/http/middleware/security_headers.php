<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\security_headers as headers;

/**
 * Adds the security headers to every response: HSTS (always use HTTPS), nosniff, and CSP (which
 * scripts and styles the page may load) when `security.headers.csp.enabled` is true.
 * The kernel already applies it; the app does not need to register it.
 *
 *   // on a route, if you removed the global one:
 *   uri::group(['middleware' => ['security.headers']], function () { ... });
 */
class security_headers extends middleware
{
    protected string $alias = 'security.headers';

    /** Prepares the headers and lets the request continue. */
    public function handle(): bool
    {
        headers::register();

        return true;
    }
}
