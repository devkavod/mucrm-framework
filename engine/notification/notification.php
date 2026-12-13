<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\mail\mail;

/**
 * Mensagem única com um ou mais canais.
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
     * true: os canais que sabem (mail, database, webhook) vão pela fila. O conteúdo
     * é montado na hora do envio e só os dados entram no payload assinado.
     */
    public bool $queue = false;

    /** Fila usada quando $queue = true. */
    public string $onQueue = 'default';

    /** Segundos de espera antes do envio pela fila. */
    public int $delay = 0;

    /**
     * Canais a usar: mail, database, webhook (e os registrados em notifier).
     *
     * @return list<string>
     */
    abstract public function via(object $notifiable): array;

    public function to_mail(object $notifiable): ?mail
    {
        return null;
    }

    /**
     * Payload gravado pelo canal database.
     *
     * @return array<string, mixed>
     */
    public function to_array(object $notifiable): array
    {
        return [];
    }

    /**
     * Destino HTTP: ['url' => string, 'payload' => array, 'method'?: string].
     *
     * @return array{url: string, payload?: array<string, mixed>, method?: string}|null
     */
    public function to_webhook(object $notifiable): ?array
    {
        return null;
    }
}
