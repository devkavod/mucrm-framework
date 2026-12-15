<?php

// A 5xx with no page of its own (502, 504...). $code is the status.
layout('errors.minimal', [
    'title'   => __('errors.5xx.title'),
    'code'    => $code,
    'message' => __('errors.5xx.message'),
]);
