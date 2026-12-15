<?php

namespace MUCRM\engine\notification;

/**
 * Where a notification goes (mail, database, webhook, …).
 */
interface channel
{
    public function send(object $notifiable, notification $notification): void;
}
