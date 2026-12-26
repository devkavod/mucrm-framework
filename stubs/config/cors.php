<?php

/**
 * CORS: which sites on other addresses may call the API from the browser (a Vue or React app on
 * another domain, a partner portal). Published by "php mucrm publish:cors".
 * Without this file, no CORS headers are sent, and the browser blocks those calls.
 *
 * Docs: https://mucrm.com.br/docs/api/cors
 */

return [
    // Paths these rules apply to. Before some calls the browser asks for permission with an OPTIONS
    // request (the "preflight"): it gets a 204 here and does not reach the route. 'api/*' matches
    // /api and everything under it; '_websocket' is where the frontend asks to receive the
    // notifications.
    'paths' => ['api/*', '_websocket'],

    // Allowed origins, with scheme and port: 'https://app.empresa.com.br',
    // 'http://localhost:5173'. Subdomain wildcard: 'https://*.empresa.com.br'.
    // '*' allows any origin (only when credentials are off).
    'allowed_origins' => array_filter(explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))),

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],

    // Headers the frontend may send. ['*'] accepts whatever the browser asks for.
    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'X-Request-ID', 'Idempotency-Key'],

    // Response headers the frontend JavaScript can read.
    'exposed_headers' => ['X-Request-ID', 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'],

    // Seconds the browser remembers the permission, without asking again.
    'max_age' => 600,

    // true lets the browser send cookies (the session) from the other site. The answer then names
    // that site, never '*'.
    'supports_credentials' => false,
];
