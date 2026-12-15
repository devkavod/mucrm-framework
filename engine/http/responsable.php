<?php

namespace MUCRM\engine\http;

/**
 * Object a handler can return for the router to send
 * (e.g. inertia('Home') returns an inertia\response).
 */
interface responsable
{
    /** Sends the status, headers, and body. */
    public function send(): void;
}
