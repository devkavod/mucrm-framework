<?php

// Nenhuma rota para o endereço.
layout('errors.minimal', [
    'title'   => 'Página não encontrada',
    'code'    => 404,
    'message' => 'O link que você seguiu pode estar quebrado ou a página pode ter sido removida.',
]);
