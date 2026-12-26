<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\websocket\websocket;

/**
 * Shows the notification on the screen of whoever has the site open (websocket\websocket).
 * The page gets to_websocket(), or to_array() when the notification does not define it.
 *
 * Nothing is stored: to keep it for later, use the database channel as well.
 */
final class websocket_channel implements queueable_channel
{
    /** Sends it to the open pages now. */
    public function send(object $notifiable, notification $notification): void
    {
        $this->deliver(self::prepare($notifiable, $notification));
    }

    /** Prepares the message and puts it on the queue. */
    public function queue(object $notifiable, notification $notification): void
    {
        send_notification_job::push_for('websocket', self::prepare($notifiable, $notification), $notification);
    }

    /** Sends a message that was already prepared. */
    public function deliver(array $prepared): void
    {
        websocket::deliver([(string) $prepared['to']], websocket::NOTIFICATION, (array) $prepared['data']);
    }

    /**
     * @return array{to: string, data: array<string, mixed>, tries: int, backoff: list<int>}
     */
    private static function prepare(object $notifiable, notification $notification): array
    {
        return [
            'to'   => websocket::address($notifiable),
            'data' => $notification->to_websocket($notifiable) ?? $notification->to_array($notifiable),
            // One quick retry is enough for a server restart; minutes later, the notice would be too old.
            'tries'   => 2,
            'backoff' => [5],
        ];
    }
}
