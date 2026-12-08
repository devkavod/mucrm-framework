<?php

// Erro 5xx sem página própria (502, 504...). $code é o código do erro.
layout('errors.minimal', [
    'title'   => 'Erro no servidor',
    'code'    => $code,
    'message' => 'O servidor não conseguiu responder agora. Tente de novo em instantes.',
]);
