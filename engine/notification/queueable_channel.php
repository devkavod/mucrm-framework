<?php

namespace MUCRM\engine\notification;

/**
 * Canal que sabe ir pela fila. Com $queue = true na notificação, o notifier chama
 * queue() em vez de send(): o canal prepara o envio agora (lendo o notifiable e a
 * notificação) e enfileira só o resultado, em dados. O worker chama deliver().
 */
interface queueable_channel extends channel
{
    public function queue(object $notifiable, notification $notification): void;

    /**
     * Executa um envio preparado por queue().
     *
     * @param array<string, mixed> $prepared
     */
    public function deliver(array $prepared): void;
}
