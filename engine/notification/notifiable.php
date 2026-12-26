<?php

namespace MUCRM\engine\notification;

/**
 * Adds notify() to a model or object that receives notifications.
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
    /** Sends the notification to this object. */
    public function notify(notification $notification): void
    {
        notifier::send($this, $notification);
    }
}
