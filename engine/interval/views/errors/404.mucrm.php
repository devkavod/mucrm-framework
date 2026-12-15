<?php

// No route matches this address.
layout('errors.minimal', [
    'title'   => __('errors.404.title'),
    'code'    => 404,
    'message' => __('errors.404.message'),
]);
