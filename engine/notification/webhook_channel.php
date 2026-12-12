<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\http\http;
use RuntimeException;

/**
 * Entrega por HTTP (pending_request / http_fake).
 */
final class webhook_channel implements channel
{
    public function send(object $notifiable, notification $notification): void
    {
        $message = $notification->to_webhook($notifiable);

        if ($message === null) {
            // Fallback: URL no notifiable + to_array como corpo.
            $url = self::url($notifiable);

            if ($url === '') {
                throw new RuntimeException('Notificação sem to_webhook() nem URL no notifiable.');
            }

            $message = [
                'url'     => $url,
                'payload' => $notification->to_array($notifiable),
                'method'  => 'POST',
            ];
        }

        $url = (string) ($message['url'] ?? '');

        if ($url === '') {
            throw new RuntimeException('Webhook sem URL.');
        }

        $method  = strtoupper((string) ($message['method'] ?? 'POST'));
        $payload = is_array($message['payload'] ?? null) ? $message['payload'] : [];

        match ($method) {
            'GET'    => http::get($url, $payload),
            'PUT'    => http::put($url, $payload),
            'DELETE' => http::delete($url, $payload),
            default  => http::post($url, $payload),
        };
    }

    private static function url(object $notifiable): string
    {
        if (method_exists($notifiable, 'route_notification_for_webhook')) {
            $routed = $notifiable->route_notification_for_webhook();

            if (is_string($routed) && $routed !== '') {
                return $routed;
            }
        }

        return '';
    }
}
