<?php

/**
 * CORS: quem pode chamar a API a partir de outro domínio (app Vue ou React em outro
 * endereço, aplicativo, portal de parceiro). Criado pelo "php mucrm publish:cors".
 * Sem este arquivo, nenhum cabeçalho CORS é enviado.
 *
 * Documentação: https://mucrm.com.br/docs/api/cors
 */

return [
    // Caminhos atendidos. O preflight (OPTIONS) desses caminhos volta 204 sem chegar
    // na rota. 'api/*' pega /api e tudo abaixo.
    'paths' => ['api/*'],

    // Origens permitidas, com esquema e porta: 'https://app.empresa.com.br',
    // 'http://localhost:5173'. Curinga de subdomínio: 'https://*.empresa.com.br'.
    // '*' libera qualquer origem (só sem credenciais).
    'allowed_origins' => array_filter(explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))),

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],

    // Cabeçalhos que o front pode mandar. ['*'] aceita os que o navegador pedir.
    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'X-Request-ID', 'Idempotency-Key'],

    // Cabeçalhos da resposta que o JavaScript do front consegue ler.
    'exposed_headers' => ['X-Request-ID', 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'],

    // Segundos que o navegador guarda o preflight.
    'max_age' => 600,

    // true para enviar cookies (sessão) entre domínios. Com true, a origem é ecoada:
    // '*' nunca é usado.
    'supports_credentials' => false,
];
