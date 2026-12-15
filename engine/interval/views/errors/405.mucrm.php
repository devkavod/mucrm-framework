<?php

// The route exists, but it does not accept this method (e.g. GET on a POST-only route).
layout('errors.minimal', [
    'title'   => __('errors.405.title'),
    'code'    => 405,
    'message' => __('errors.405.message'),
]);
