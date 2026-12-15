<?php

/**
 * Named limiters, used on routes as throttle:{name}. Published by
 * "php mucrm publish:rate-limits". For a simple limit, throttle:60,1 is enough.
 *
 * The count is per signed-in user (auth:api or session) or, with no login, per IP.
 *
 * Docs: https://mucrm.com.br/docs/api/rate-limiting
 */

use MUCRM\engine\http\rate_limit;

return [
    // throttle:api — 60 per minute.
    'api' => rate_limit::per_minute(60),

    // throttle:login — 5 attempts per minute per IP, signed in or not.
    'login' => rate_limit::per_minute(5)->by_ip(),

    // Several limits: all of them apply (10 per minute and 200 per day).
    'uploads' => [rate_limit::per_minute(10), rate_limit::per_day(200)],

    // Per request: a function that decides the limit.
    // 'reports' => fn () => request()->api_user()?->is_admin ? rate_limit::none() : rate_limit::per_minute(10),
];
