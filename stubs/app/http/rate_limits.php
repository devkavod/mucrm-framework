<?php

/**
 * Limitadores com nome, usados nas rotas como throttle:{nome}. Criado pelo
 * "php mucrm publish:rate-limits". Para um limite simples, throttle:60,1 basta.
 *
 * A conta é do usuário logado (auth:api ou sessão) ou, sem login, do IP.
 *
 * Documentação: https://mucrm.com.br/docs/api/rate-limiting
 */

use MUCRM\engine\http\rate_limit;

return [
    // throttle:api — 60 por minuto.
    'api' => rate_limit::per_minute(60),

    // throttle:login — 5 tentativas por minuto por IP, logado ou não.
    'login' => rate_limit::per_minute(5)->by_ip(),

    // Vários limites: valem todos (10 por minuto e 200 por dia).
    'uploads' => [rate_limit::per_minute(10), rate_limit::per_day(200)],

    // Por requisição: uma função que decide o limite.
    // 'reports' => fn () => request()->api_user()?->is_admin ? rate_limit::none() : rate_limit::per_minute(10),
];
