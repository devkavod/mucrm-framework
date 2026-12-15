<?php

namespace MUCRM\engine\notification;

/**
 * Shortcut for models and objects that receive notifications.
 *
 *   class user {
 *       use notifiable;
 *       public string $email;
 *   }
 *
 *   $user->notify(new order_shipped($order));
 */
trait notifiable
{
    public function notify(notification $notification): void
    {
        notifier::send($this, $notification);
    }
}
