<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\mail\mailer;
use RuntimeException;

/**
 * Entrega pelo mailer SMTP (ou mail_fake nos testes).
 */
final class mail_channel implements channel
{
    public function send(object $notifiable, notification $notification): void
    {
        $mail = $notification->to_mail($notifiable);

        if ($mail === null) {
            throw new RuntimeException('Notificação sem to_mail() para o canal mail.');
        }

        $to = self::address($notifiable);

        if ($to === '') {
            throw new RuntimeException('Notifiable sem endereço de e-mail (email ou route_notification_for_mail).');
        }

        mailer::send($to, $mail);
    }

    private static function address(object $notifiable): string
    {
        if (method_exists($notifiable, 'route_notification_for_mail')) {
            $routed = $notifiable->route_notification_for_mail();

            if (is_string($routed) && $routed !== '') {
                return $routed;
            }
        }

        if (isset($notifiable->email) && is_string($notifiable->email)) {
            return $notifiable->email;
        }

        return '';
    }
}
