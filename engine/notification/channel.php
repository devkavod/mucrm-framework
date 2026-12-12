<?php

namespace MUCRM\engine\notification;

/**
 * Destino de uma notificação (e-mail, banco, webhook, …).
 */
interface channel
{
    public function send(object $notifiable, notification $notification): void;
}
