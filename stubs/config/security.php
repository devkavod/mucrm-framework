<?php

/**
 * Cabeçalhos de segurança das respostas HTML. Criado pelo
 * "php mucrm publish:security". Sem este arquivo, valem os padrões do engine.
 *
 * Documentação: https://mucrm.com.br/docs/tools/security
 */

return [
    'headers' => [
        // false desliga CSP, HSTS e X-Content-Type-Options.
        'enabled' => true,

        // null = política do engine (em debug libera o Vite em localhost).
        // Troque a string para liberar CDN, analytics, etc.
        'csp' => null,

        'hsts' => [
            // Só sai em HTTPS. Em http://localhost não aparece.
            'enabled'            => true,
            'max_age'            => 31536000,
            'include_subdomains' => true,
            'preload'            => false,
        ],

        // 'nosniff' ou '' para não enviar.
        'x_content_type_options' => 'nosniff',
    ],
];
