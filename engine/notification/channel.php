<?php

namespace MUCRM\engine\notification;

/**
 * A way to deliver a notification (mail, database, webhook, websocket or one from the app).
 */
interface channel
{
    /** Delivers the notification now. $notifiable is who receives it (a user, for example). */
    public function send(object $notifiable, notification $notification): void;
}
