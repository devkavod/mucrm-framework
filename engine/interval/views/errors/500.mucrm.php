<?php

// Erro no servidor. Com debug ligado, o engine mostra a tela de depuração (exception.mucrm.php) no lugar desta.
layout('errors.minimal', [
    'title'   => __('errors.500.title'),
    'code'    => 500,
    'message' => __('errors.500.message'),
]);
