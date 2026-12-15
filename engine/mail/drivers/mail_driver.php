<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\mail\message;

/**
 * Mail transport, chosen in system.mail.driver: smtp, log, array or http.
 * On failure it throws (on the queue, the worker tries again).
 */
interface mail_driver
{
    public function send(message $message): void;
}
