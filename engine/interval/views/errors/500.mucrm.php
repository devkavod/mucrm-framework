<?php

// Erro no servidor. Com debug ligado, o engine mostra a tela de depuração (exception.mucrm.php) no lugar desta.
layout('errors.minimal', [
    'title'   => 'Erro no servidor',
    'code'    => 500,
    'message' => 'Algo deu errado do nosso lado. Tente de novo em instantes.',
]);
