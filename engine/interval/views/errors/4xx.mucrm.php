<?php

// Erro 4xx sem página própria (401, 429...). $code é o código do erro.
layout('errors.minimal', [
    'title'   => 'Não foi possível abrir a página',
    'code'    => $code,
    'message' => 'O pedido não pôde ser atendido.',
]);
