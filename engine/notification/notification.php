<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\mail\mail;

/**
 * One message, one or more channels: mail, database, webhook, websocket.
 *
 *   class order_shipped extends notification
 *   {
 *       public function via(object $notifiable): array
 *       {
 *           return ['mail', 'webhook'];
 *       }
 *
 *       public function to_mail(object $notifiable): mail
 *       {
 *           return new shipped_mail($this->order);
 *       }
 *
 *       public function to_webhook(object $notifiable): array
 *       {
 *           return ['url' => 'https://hooks.exemplo.com', 'payload' => ['id' => $this->order->id]];
 *       }
 *   }
 */
abstract class notification
{
    /**
     * true: channels that know how (mail, database, webhook, websocket) go through the queue.
     * The content is built at send time; only data goes into the signed payload.
     */
    public bool $queue = false;

    /** Queue used when $queue = true. */
    public string $onQueue = 'default';

    /** Seconds to wait before the queued send. */
    public int $delay = 0;

    /**
     * Channels to use: mail, database, webhook, websocket (and any registered on notifier).
     *
     * @return list<string>
     */
    abstract public function via(object $notifiable): array;

    public function to_mail(object $notifiable): ?mail
    {
        return null;
    }

    /**
     * Payload stored by the database channel.
     *
     * @return array<string, mixed>
     */
    public function to_array(object $notifiable): array
    {
        return [];
    }

    /**
     * What the page receives on the websocket channel (onNotification()); null sends to_array().
     *
     * @return array<string, mixed>|null
     */
    public function to_websocket(object $notifiable): ?array
    {
        return null;
    }

    /**
     * HTTP target: ['url' => string, 'payload' => array, 'method'?: string].
     *
     * @return array{url: string, payload?: array<string, mixed>, method?: string}|null
     */
    public function to_webhook(object $notifiable): ?array
    {
        return null;
    }
}
