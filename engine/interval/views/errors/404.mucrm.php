<?php

// Nenhuma rota para o endereço.
layout('errors.minimal', [
    'title'   => __('errors.404.title'),
    'code'    => 404,
    'message' => __('errors.404.message'),
]);
