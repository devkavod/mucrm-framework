<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\support\log;
use Throwable;

/**
 * Despacha a notificação pelos canais declarados em via().
 * Falha num canal é registrada e não cancela os outros.
 *
 *   notifier::send($user, new order_shipped($order));
 */
final class notifier
{
    /** @var array<string, channel> */
    private static array $channels = [];

    /** @var list<array{channel: string, error: string}> */
    private static array $failures = [];

    public static function send(object $notifiable, notification $notification): void
    {
        self::boot_defaults();
        self::$failures = [];

        foreach ($notification->via($notifiable) as $name) {
            $name = strtolower(trim((string) $name));

            if ($name === '' || !isset(self::$channels[$name])) {
                self::$failures[] = [
                    'channel' => $name,
                    'error'   => "Canal de notificação desconhecido: {$name}",
                ];
                log::error('Canal de notificação desconhecido: ' . $name);

                continue;
            }

            try {
                self::$channels[$name]->send($notifiable, $notification);
            } catch (Throwable $e) {
                self::$failures[] = [
                    'channel' => $name,
                    'error'   => $e->getMessage(),
                ];
                log::error('Falha no canal de notificação ' . $name . ': ' . $e->getMessage());
            }
        }
    }

    public static function extend(string $name, channel $channel): void
    {
        self::$channels[strtolower($name)] = $channel;
    }

    /**
     * @return list<array{channel: string, error: string}>
     */
    public static function failures(): array
    {
        return self::$failures;
    }

    public static function flush_for_test(): void
    {
        self::$channels = [];
        self::$failures = [];
    }

    private static function boot_defaults(): void
    {
        self::$channels['mail'] ??= new mail_channel();
        self::$channels['database'] ??= new database_channel();
        self::$channels['webhook'] ??= new webhook_channel();
    }
}
