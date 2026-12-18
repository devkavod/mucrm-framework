<?php

/**
 * HTTP error page titles and messages.
 */
return [
    '403' => [
        'title'   => 'Access denied',
        'message' => 'You do not have permission to access this page.',
    ],
    '404' => [
        'title'   => 'Page not found',
        'message' => 'The link you followed may be broken, or the page may have been removed.',
    ],
    '405' => [
        'title'   => 'Method not allowed',
        'message' => 'This address does not accept that kind of request.',
    ],
    '419' => [
        'title'   => 'Page expired',
        'message' => 'For security, the form expired. Refresh the page and submit again.',
    ],
    '500' => [
        'title'   => 'Server error',
        'message' => 'Something went wrong on our side. Try again in a moment.',
    ],
    '503' => [
        'title'   => 'Under maintenance',
        'message' => 'We are doing a quick maintenance. Please come back in a few minutes.',
    ],
    '4xx' => [
        'title'   => 'Unable to open the page',
        'message' => 'The request could not be completed.',
    ],
    '5xx' => [
        'title'   => 'Server error',
        'message' => 'The server could not respond right now. Try again in a moment.',
    ],
    // Texts of js_recovery() and handleExpiredSession() (Inertia).
    'recovery' => [
        'failed'  => 'This page could not be opened.',
        'retry'   => 'Try again',
        'stale'   => 'The page was open for too long. Check the data and try again.',
        'expired' => 'Your session expired. Sign in again to continue.',
    ],
];
