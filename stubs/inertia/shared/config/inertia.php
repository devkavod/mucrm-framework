<?php

/**
 * Inertia (Vue ou React). Leia com config('inertia.chave').
 *
 * Props compartilhadas, versão dos assets e root view ficam no middleware
 * app/http/middlewares/handle_inertia_requests.php.
 *
 * Documentação: https://mucrm.com.br/docs
 */

return [
    // Rotas nomeadas que o route() do JavaScript enxerga (curinga: *).
    // Vazio = todas. Ex.: 'except' => ['admin.*'] esconde as rotas do painel.
    'routes' => [
        'only' => [],
        'except' => [],
    ],

    // Criptografa o estado das páginas no histórico do navegador (requer HTTPS).
    'history' => [
        'encrypt' => false,
    ],
];
