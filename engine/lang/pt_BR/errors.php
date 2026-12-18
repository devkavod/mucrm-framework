<?php

/**
 * Títulos e textos das páginas de erro HTTP do motor.
 */
return [
    '403' => [
        'title'   => 'Acesso negado',
        'message' => 'Você não tem permissão para acessar esta página.',
    ],
    '404' => [
        'title'   => 'Página não encontrada',
        'message' => 'O link que você seguiu pode estar quebrado ou a página pode ter sido removida.',
    ],
    '405' => [
        'title'   => 'Método não permitido',
        'message' => 'Este endereço não aceita esse tipo de requisição.',
    ],
    '419' => [
        'title'   => 'Página expirada',
        'message' => 'Por segurança, o formulário expirou. Atualize a página e envie de novo.',
    ],
    '500' => [
        'title'   => 'Erro no servidor',
        'message' => 'Algo deu errado do nosso lado. Tente de novo em instantes.',
    ],
    '503' => [
        'title'   => 'Em manutenção',
        'message' => 'Estamos fazendo uma manutenção rápida. Volte em alguns minutos.',
    ],
    '4xx' => [
        'title'   => 'Não foi possível abrir a página',
        'message' => 'O pedido não pôde ser atendido.',
    ],
    '5xx' => [
        'title'   => 'Erro no servidor',
        'message' => 'O servidor não conseguiu responder agora. Tente de novo em instantes.',
    ],
    // Textos do js_recovery() e do handleExpiredSession() (Inertia).
    'recovery' => [
        'failed'  => 'Não foi possível abrir esta página.',
        'retry'   => 'Tentar de novo',
        'stale'   => 'A página ficou aberta por muito tempo. Confira os dados e tente de novo.',
        'expired' => 'Sua sessão venceu. Entre de novo para continuar.',
    ],
];
