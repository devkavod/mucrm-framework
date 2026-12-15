<?php

// Server error. With debug on, the engine shows the debug screen (exception.mucrm.php) instead of this page.
layout('errors.minimal', [
    'title'   => __('errors.500.title'),
    'code'    => 500,
    'message' => __('errors.500.message'),
]);
