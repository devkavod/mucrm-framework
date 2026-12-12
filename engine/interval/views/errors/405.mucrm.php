<?php

// A rota existe, mas não aceita esse método (ex.: GET numa rota só POST).
layout('errors.minimal', [
    'title'   => __('errors.405.title'),
    'code'    => 405,
    'message' => __('errors.405.message'),
]);
