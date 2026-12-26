<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\mail\message;

/**
 * A way to send email, chosen in system.mail.driver: smtp, log, array or http.
 * On failure it throws (on the queue, the worker tries again).
 */
interface mail_driver
{
    /** Sends the message, or throws when it cannot. */
    public function send(message $message): void;
}
