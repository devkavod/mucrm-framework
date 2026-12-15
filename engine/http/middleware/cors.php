<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\cors as policy;

/**
 * CORS middleware: applies the config/cors.php policy on a route that is not in
 * 'paths' (paths listed there are handled by the kernel, including preflight).
 *
 *   uri::get('/catalog.json', [catalog_handler::class, 'index'])->middleware('cors');
 *
 * Preflight (OPTIONS) only reaches here if there is an OPTIONS route; to skip
 * that route, put the path in 'paths'.
 */
class cors extends middleware
{
    protected string $alias = 'cors';

    public function handle(): bool
    {
        $result = policy::resolve($_SERVER, null, true);

        if ($result === null) {
            return true;
        }

        // Preflight already answered: do not continue to the handler.
        return !policy::emit($result);
    }
}
