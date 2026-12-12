<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\database\connection;
use RuntimeException;

/**
 * Grava uma linha na tabela notifications (id, type, notifiable_type,
 * notifiable_id, data, created_at). A migration fica no aplicativo.
 */
final class database_channel implements channel
{
    public function send(object $notifiable, notification $notification): void
    {
        $data = $notification->to_array($notifiable);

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

        $db = connection::get_instance();

        $db->statement(
            'INSERT INTO notifications (id, type, notifiable_type, notifiable_id, data, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [
                bin2hex(random_bytes(16)),
                get_class($notification),
                $type,
                (string) $id,
                json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                date('Y-m-d H:i:s'),
            ]
        );
    }
}
