<?php

/**
 * Security headers on HTML responses. Published by
 * "php mucrm publish:security". Without this file, the engine defaults apply.
 *
 * Docs: https://mucrm.com.br/docs/tools/security
 */

return [
    'headers' => [
        // false turns off CSP, HSTS, and X-Content-Type-Options.
        'enabled' => true,

        // CSP is off by default, so it does not block images, fonts, scripts,
        // or external APIs. Turn it on when you are ready.
        'csp' => [
            'enabled' => false,

            // enforce | report-only | disabled
            'mode' => 'enforce',

            // null = the engine's built-in strict policy when enabled=true.
            // To allow external URLs, list them in the directives:
            //
            // 'policy' => implode('; ', [
            //     "default-src 'self'",
            //     "img-src 'self' data: https://cdn.exemplo.com https://*.supabase.co",
            //     "font-src 'self' https://fonts.gstatic.com",
            //     "style-src 'self' https://fonts.googleapis.com",
            //     "script-src 'self' https://cdn.exemplo.com",
            //     "connect-src 'self' https://api.exemplo.com",
            //     "frame-ancestors 'self'",
            // ]),
            'policy' => null,
        ],

        'hsts' => [
            // Sent only over HTTPS. Not sent on http://localhost.
            'enabled'            => true,
            'max_age'            => 31536000,
            'include_subdomains' => true,
            'preload'            => false,
        ],

        // 'nosniff', or '' to skip the header.
        'x_content_type_options' => 'nosniff',
    ],
];
