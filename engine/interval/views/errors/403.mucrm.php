<?php

// No permission to open this page.
layout('errors.minimal', [
    'title'   => __('errors.403.title'),
    'code'    => 403,
    'message' => __('errors.403.message'),
]);
