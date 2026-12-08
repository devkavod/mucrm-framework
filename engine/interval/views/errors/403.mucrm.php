<?php

// Sem permissão para abrir a página.
layout('errors.minimal', [
    'title'   => 'Acesso negado',
    'code'    => 403,
    'message' => 'Você não tem permissão para acessar esta página.',
]);
