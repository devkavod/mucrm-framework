<?php

// Erro 5xx sem página própria (502, 504...). $code é o código do erro.
layout('errors.minimal', [
    'title'   => __('errors.5xx.title'),
    'code'    => $code,
    'message' => __('errors.5xx.message'),
]);
