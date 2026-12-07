<?php

/**
 * Inertia (Vue ou React). Arquivo opcional: sem ele, valem exatamente os valores abaixo.
 * Gerado por "php mucrm publish:inertia --config". Apague o que não mudar.
 *
 * Não há middleware para registrar. Toda página já recebe errors, auth (um item
 * por guard logado: auth.user, auth.admin...) e app.name. Para compartilhar mais,
 * chame inertia()->share() de onde fizer sentido:
 *
 *   inertia()->share('cart', fn () => cart::summary());
 *
 * Documentação: https://mucrm.com.br/docs
 */

return [
    // View da primeira visita: themes/{tema}/app.mucrm.php (sem ela, a do tema default
    // e, por último, a do framework).
    'root_view' => 'app',

    // Versão dos assets. null = hash de public/build/manifest.json, que muda a cada build.
    // Quando muda, o navegador recarrega a página inteira na próxima navegação.
    'version' => null,

    // Rotas nomeadas que o to() do JavaScript enxerga (curinga: *).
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
