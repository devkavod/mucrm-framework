<?php

/**
 * Security headers of the HTML responses. Published by
 * "php mucrm publish:security". Without this file, the framework's defaults apply.
 *
 * Docs: https://mucrm.com.br/docs/tools/security
 */

return [
    'headers' => [
        // false turns off all of them: CSP, HSTS, X-Content-Type-Options, and X-Frame-Options.
        'enabled' => true,

        // CSP: a list of the addresses the page may load scripts, images and fonts from. Off by
        // default, so nothing is blocked by surprise. Turn it on when you know what the site uses.
        'csp' => [
            'enabled' => false,

            // enforce = blocks | report-only = only warns in the browser console | disabled = off
            'mode' => 'enforce',

            // null = the framework's strict policy (only files from this site) when enabled=true.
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
            // HSTS: the browser remembers to open the site only with HTTPS. Sent only over HTTPS.
            'enabled'            => true,
            'max_age'            => 31536000,
            'include_subdomains' => true,
            'preload'            => false,
        ],

        // 'nosniff' (the browser does not guess the file type), or '' to skip the header.
        'x_content_type_options' => 'nosniff',

        // Which sites may show these pages inside an iframe: 'SAMEORIGIN' (only this site), 'DENY'
        // (none), or '' to allow any.
        'x_frame_options' => 'SAMEORIGIN',
    ],
];
