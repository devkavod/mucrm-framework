<?php

/**
 * CORS: who may call the API from another origin (a Vue or React app on another
 * host, a mobile app, a partner portal). Published by "php mucrm publish:cors".
 * Without this file, no CORS headers are sent.
 *
 * Docs: https://mucrm.com.br/docs/api/cors
 */

return [
    // Paths this covers. Preflight (OPTIONS) on these paths returns 204 and never
    // reaches the route. 'api/*' matches /api and everything under it; '_websocket' is
    // where the frontend asks for access to the notifications.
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

    // Seconds the browser caches the preflight.
    'max_age' => 600,

    // true sends cookies (the session) across origins. When true, the origin is echoed
    // back: '*' is never used.
    'supports_credentials' => false,
];
