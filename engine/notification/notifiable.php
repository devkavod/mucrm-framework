<?php

namespace MUCRM\engine\notification;

/**
 * Atalho para modelos/objetos que recebem notificações.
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
