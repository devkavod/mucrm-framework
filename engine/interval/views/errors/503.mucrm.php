<?php

// Modo manutenção (php mucrm down). Recebe $retry: segundos sugeridos para tentar de novo.
layout('errors.minimal', [
    'title'   => __('errors.503.title'),
    'code'    => 503,
    'message' => __('errors.503.message'),
]);
