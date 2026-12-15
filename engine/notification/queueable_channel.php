<?php

namespace MUCRM\engine\notification;

/**
 * A channel that can go through the queue. With $queue = true on the notification,
 * the notifier calls queue() instead of send(): the channel prepares the delivery
 * now (reading the notifiable and the notification) and queues only the result, as
 * data. The worker calls deliver().
 */
interface queueable_channel extends channel
{
    public function queue(object $notifiable, notification $notification): void;

    /**
     * Runs a delivery prepared by queue().
     *
     * @param array<string, mixed> $prepared
     */
    public function deliver(array $prepared): void;
}
