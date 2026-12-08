<?php

/**
 * Inertia (Vue ou React). Criado pelo "php mucrm publish:inertia". Sem este arquivo,
 * valem os mesmos padrões abaixo.
 *
 * Não há middleware para registrar. Toda página já recebe errors, auth (um item
 * por guard logado: auth.user, auth.admin...) e app.name.
 *
 * Documentação: https://mucrm.com.br/docs
 */

return [
    // Props que toda página recebe, além das padrão. No Vue: usePage().props.store.
    //
    // Sempre com fn () => ...: o valor é calculado na hora em que a página é montada.
    // Sem o fn, ele seria calculado ao carregar o config, em toda requisição (até no
    // CLI e no php mucrm migrate), antes de todos os configs estarem lidos, e o
    // cache:compile de produção guardaria o valor daquele momento para sempre.
    //
    //   'store' => fn () => [
    //       'name'     => config('app.server.name'),
    //       'whatsapp' => config('app.store.whatsapp'),
    //   ],
    //   'menu' => fn () => category::menu(),   // use MUCRM\shared\models\category; no topo
    'shared' => [
        //
    ],

    // View da primeira visita: themes/{tema}/app.mucrm.php (sem ela, a do tema default
    // e, por último, a do framework).
    'root_view' => 'app',

    // Versão dos assets. null = hash de public/build/manifest.json, que muda a cada build.
    // Quando muda, o navegador recarrega a página inteira na próxima navegação.
    'version' => null,

    // Rotas nomeadas que o to() do JavaScript enxerga (curinga: *).
    // Vazio = todas. Ex.: 'except' => ['admin.*'] esconde as rotas do painel das páginas da
    // loja; as páginas do painel (rotas admin.*) continuam recebendo todas.
    'routes' => [
        'only' => [],
        'except' => [],
    ],

    // Criptografa o estado das páginas no histórico do navegador (requer HTTPS).
    'history' => [
        'encrypt' => false,
    ],
];
