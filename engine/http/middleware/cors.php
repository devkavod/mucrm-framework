<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\cors as policy;

/**
 * Middleware 'cors': applies the rules of config/cors.php on a route that is not in 'paths'
 * (the kernel already handles the ones in 'paths').
 *
 *   uri::get('/catalog.json', [catalog_handler::class, 'index'])->middleware('cors');
 *
 * The browser's permission request (OPTIONS, the "preflight") only arrives here if the route
 * accepts OPTIONS. To avoid creating that route, put the path in 'paths'.
 */
class cors extends middleware
{
    protected string $alias = 'cors';

    /** Adds the CORS headers. Stops the request when it was only the browser asking for permission. */
    public function handle(): bool
    {
        $result = policy::resolve($_SERVER, null, true);

        if ($result === null) {
            return true;
        }

        // The permission request was already answered: the handler does not run.
        return !policy::emit($result);
    }
}
