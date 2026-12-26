<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\mail\mail;
use MUCRM\engine\mail\mailer;
use MUCRM\engine\mail\message;
use RuntimeException;

/**
 * Delivers by email, through mailer (system.mail.driver, or mail_fake in tests).
 * With $queue = true, it goes through mailer::queue().
 */
final class mail_channel implements queueable_channel
{
    /** Sends the email now. */
    public function send(object $notifiable, notification $notification): void
    {
        mailer::send(self::address($notifiable), self::mail($notifiable, $notification));
    }

    /** Puts the email on the queue. */
    public function queue(object $notifiable, notification $notification): void
    {
        if (!mailer::queue(self::address($notifiable), self::mail($notifiable, $notification), $notification->delay, $notification->onQueue)) {
            throw new RuntimeException('A fila recusou o e-mail da notificação.');
        }
    }

    /** Sends an email that was already prepared. */
    public function deliver(array $prepared): void
    {
        mailer::send_message(message::from_array((array) ($prepared['message'] ?? [])));
    }

    private static function mail(object $notifiable, notification $notification): mail
    {
        $mail = $notification->to_mail($notifiable);

        if ($mail === null) {
            throw new RuntimeException('Notificação sem to_mail() para o canal mail.');
        }

        return $mail;
    }

    private static function address(object $notifiable): string
    {
        if (method_exists($notifiable, 'route_notification_for_mail')) {
            $routed = $notifiable->route_notification_for_mail();

            if (is_string($routed) && $routed !== '') {
                return $routed;
            }
        }

        if (isset($notifiable->email) && is_string($notifiable->email) && $notifiable->email !== '') {
            return $notifiable->email;
        }

        throw new RuntimeException('Notifiable sem endereço de e-mail (email ou route_notification_for_mail).');
    }
}
