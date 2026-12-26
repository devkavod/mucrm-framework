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
     * true: the mail, database, webhook and websocket channels deliver through the queue. The
     * content is prepared now, and only the result (signed) goes on the queue.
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

    /** The email to send, for the mail channel. */
    public function to_mail(object $notifiable): ?mail
    {
        return null;
    }

    /**
     * What the database channel saves in the data column.
     *
     * @return array<string, mixed>
     */
    public function to_array(object $notifiable): array
    {
        return [];
    }

    /**
     * What the page receives in onNotification(), for the websocket channel. null uses to_array().
     *
     * @return array<string, mixed>|null
     */
    public function to_websocket(object $notifiable): ?array
    {
        return null;
    }

    /**
     * Where the webhook channel sends the data: ['url' => string, 'payload' => array (the data),
     * 'method'?: string].
     *
     * @return array{url: string, payload?: array<string, mixed>, method?: string}|null
     */
    public function to_webhook(object $notifiable): ?array
    {
        return null;
    }
}
