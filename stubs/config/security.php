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

        // CSP desativado por padrão: não bloqueia imagens, fontes, scripts
        // ou APIs externas. Ative explicitamente quando estiver pronto.
        'csp' => [
            'enabled' => false,

            // enforce | report-only | disabled
            'mode' => 'enforce',

            // null = política restritiva nativa do engine quando enabled=true.
            // Para liberar URLs externas, liste-as nas diretivas:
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
