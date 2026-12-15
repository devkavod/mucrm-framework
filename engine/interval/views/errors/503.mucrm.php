<?php

// Maintenance mode (php mucrm down). Receives $retry: suggested seconds before trying again.
layout('errors.minimal', [
    'title'   => __('errors.503.title'),
    'code'    => 503,
    'message' => __('errors.503.message'),
]);
