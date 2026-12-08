<?php

/**
 * Login e tokens da API. Criado pelo "php mucrm publish:auth". Sem este arquivo, valem os
 * mesmos valores abaixo.
 *
 * Documentação: https://mucrm.com.br/docs/core/auth
 */

return [
    // Model dos usuários do login (auth()->user()). Troque só se o app usar outro, por
    // exemplo \MUCRM\shared\models\admin::class.
    'model' => \MUCRM\shared\models\user::class,

    // Quem pode chamar /api/*. Aceita IPs ('203.0.113.10'), faixas ('10.0.0.0/8'),
    // origens ('https://app.exemplo.com') e domínios ('*.exemplo.com'). ['*'] = todos.
    'allowed' => ['*'],

    // Tokens de API ($user->create_token(...)). O token mostrado ao cliente começa com o
    // prefixo, e só o hash dele fica no banco.
    'token_prefix' => 'mcrm_',
    'token_bytes'  => 40,

    // Token do login ($user->create_login_token()): um por usuário, com este nome. Um login
    // novo apaga o anterior. Dias até expirar; null = não expira.
    'login_token_name'     => 'login',
    'login_token_ttl_days' => null,

    // Cache (pasta e minutos) que guarda qual registro do banco é de cada token, para não
    // procurar pelo hash em toda requisição.
    'cache_store'                => 'api_tokens',
    'cache_ttl_minutes'          => 5,
    // De quantos em quantos minutos o last_used_at do token é gravado.
    'last_used_throttle_minutes' => 5,
];
