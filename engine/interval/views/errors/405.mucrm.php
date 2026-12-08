<?php

// A rota existe, mas não aceita esse método (ex.: GET numa rota só POST).
layout('errors.minimal', [
    'title'   => 'Método não permitido',
    'code'    => 405,
    'message' => 'Este endereço não aceita esse tipo de requisição.',
]);
