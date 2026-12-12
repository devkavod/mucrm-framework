<?php

// Erro 4xx sem página própria (401, 429...). $code é o código do erro.
layout('errors.minimal', [
    'title'   => __('errors.4xx.title'),
    'code'    => $code,
    'message' => __('errors.4xx.message'),
]);
