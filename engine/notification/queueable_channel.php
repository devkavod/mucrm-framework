<?php

namespace MUCRM\engine\notification;

/**
 * A channel that can deliver through the queue. When the notification has $queue = true, the
 * notifier calls queue() instead of send(). queue() prepares everything now and puts only the
 * result on the queue; later, the worker calls deliver().
 */
interface queueable_channel extends channel
{
    /** Prepares the delivery and puts it on the queue. */
    public function queue(object $notifiable, notification $notification): void;

    /**
     * Makes the delivery that queue() prepared.
     *
     * @param array<string, mixed> $prepared
     */
    public function deliver(array $prepared): void;
}
