<?php

// CSRF token missing or expired.
layout('errors.minimal', [
    'title'   => __('errors.419.title'),
    'code'    => 419,
    'message' => __('errors.419.message'),
]);
