<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\mail\message;

/**
 * Transporte de e-mail, escolhido em system.mail.driver: smtp, log, array ou http.
 * Em falha, lança exceção (na fila, o worker tenta de novo).
 */
interface mail_driver
{
    public function send(message $message): void;
}
