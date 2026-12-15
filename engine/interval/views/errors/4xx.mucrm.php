<?php

// A 4xx with no page of its own (401, 429...). $code is the status.
layout('errors.minimal', [
    'title'   => __('errors.4xx.title'),
    'code'    => $code,
    'message' => __('errors.4xx.message'),
]);
