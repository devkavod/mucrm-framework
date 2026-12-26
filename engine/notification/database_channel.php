<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\database\connection;
use RuntimeException;

/**
 * Saves the notification in the notifications table (id, type, notifiable_type, notifiable_id,
 * data, created_at). The migration belongs to the app.
 * With $queue = true, the row is prepared now and the worker saves it.
 */
final class database_channel implements queueable_channel
{
    /** Saves the notification now. */
    public function send(object $notifiable, notification $notification): void
    {
        $this->deliver(self::prepare($notifiable, $notification));
    }

    /** Prepares the row and leaves the saving to the worker. */
    public function queue(object $notifiable, notification $notification): void
    {
        send_notification_job::push_for('database', self::prepare($notifiable, $notification), $notification);
    }

    /** Saves the row prepared by send() or queue(). */
    public function deliver(array $prepared): void
    {
        connection::get_instance()->statement(
            'INSERT INTO notifications (id, type, notifiable_type, notifiable_id, data, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [
                bin2hex(random_bytes(16)),
                (string) ($prepared['type'] ?? ''),
                (string) ($prepared['notifiable_type'] ?? ''),
                (string) ($prepared['notifiable_id'] ?? ''),
                json_encode($prepared['data'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (string) ($prepared['created_at'] ?? date('Y-m-d H:i:s')),
            ]
        );
    }

    /**
     * The notification row, as data.
     *
     * @return array{type: string, notifiable_type: string, notifiable_id: string, data: array<string, mixed>, created_at: string}
     */
    private static function prepare(object $notifiable, notification $notification): array
    {
        $type = method_exists($notifiable, 'route_notification_for_database_type')
            ? (string) $notifiable->route_notification_for_database_type()
            : get_class($notifiable);

        $id = null;

        if (method_exists($notifiable, 'route_notification_for_database_id')) {
            $id = $notifiable->route_notification_for_database_id();
        } elseif (isset($notifiable->id)) {
            $id = $notifiable->id;
        }

        if ($id === null || $id === '') {
            throw new RuntimeException('Notifiable sem id para o canal database.');
        }

        return [
            'type'            => get_class($notification),
            'notifiable_type' => $type,
            'notifiable_id'   => (string) $id,
            'data'            => $notification->to_array($notifiable),
            'created_at'      => date('Y-m-d H:i:s'),
        ];
    }
}
