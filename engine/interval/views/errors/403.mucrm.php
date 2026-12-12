<?php

// Sem permissão para abrir a página.
layout('errors.minimal', [
    'title'   => __('errors.403.title'),
    'code'    => 403,
    'message' => __('errors.403.message'),
]);
