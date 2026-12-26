<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\support\log;
use Throwable;

/**
 * Sends the notification through the channels declared in via().
 * An error on one channel is recorded, and the other channels still deliver.
 *
 *   notifier::send($user, new order_shipped($order));
 */
final class notifier
{
    /** @var array<string, channel> */
    private static array $channels = [];

    /** @var list<array{channel: string, error: string}> */
    private static array $failures = [];

    /** Delivers through each channel of via(). The errors are in failures(). */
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
                $channel = self::$channels[$name];

                // A channel of the app that has no queue() delivers now, even with $queue = true.
                if ($notification->queue && $channel instanceof queueable_channel) {
                    $channel->queue($notifiable, $notification);
                } else {
                    $channel->send($notifiable, $notification);
                }
            } catch (Throwable $e) {
                self::$failures[] = [
                    'channel' => $name,
                    'error'   => $e->getMessage(),
                ];
                log::error('Falha no canal de notificação ' . $name . ': ' . $e->getMessage());
            }
        }
    }

    /** Registers a channel of the app, to be used by this name in via(). */
    public static function extend(string $name, channel $channel): void
    {
        self::$channels[strtolower($name)] = $channel;
    }

    /** The channel registered under this name (defaults included), or null. */
    public static function channel(string $name): ?channel
    {
        self::boot_defaults();

        return self::$channels[strtolower(trim($name))] ?? null;
    }

    /**
     * The channels that failed in the last send().
     *
     * @return list<array{channel: string, error: string}>
     */
    public static function failures(): array
    {
        return self::$failures;
    }

    /** Tests: forgets the registered channels and the errors. */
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
        self::$channels['websocket'] ??= new websocket_channel();
    }
}
