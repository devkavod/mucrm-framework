<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;

/**
 * Delivers the notification on one channel, when $queue = true. Each channel has its own job:
 * if the webhook fails and is tried again, the row in the database is not saved twice.
 *
 * Job data: ['channel' => 'webhook', 'prepared' => [...]].
 */
final class send_notification_job extends job
{
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    /**
     * A channel can choose how many attempts and how long to wait between them ('tries' and
     * 'backoff' in 'prepared'). The worker creates the job again on each attempt, so they are read
     * here every time.
     *
     * @param array<string, mixed> $data
     */
    public function __construct(array $data = [])
    {
        parent::__construct($data);

        $prepared = is_array($data['prepared'] ?? null) ? $data['prepared'] : [];

        if (isset($prepared['tries']) && (int) $prepared['tries'] > 0) {
            $this->tries = (int) $prepared['tries'];
        }

        if (isset($prepared['backoff']) && is_array($prepared['backoff']) && $prepared['backoff'] !== []) {
            $this->backoff = array_values(array_map(static fn ($s): int => max(0, (int) $s), $prepared['backoff']));
        }
    }

    /**
     * Puts the delivery prepared by a channel on the queue. If the queue refuses it, throws, and
     * the notifier records the channel in failures().
     *
     * @param array<string, mixed> $prepared
     */
    public static function push_for(string $channel, array $prepared, notification $notification): bool
    {
        $job        = new self(['channel' => $channel, 'prepared' => $prepared]);
        $job->queue = $notification->onQueue;

        if (!queue::push($job, $notification->delay)) {
            throw new \RuntimeException("A fila recusou a notificação do canal {$channel}.");
        }

        return true;
    }

    /** Calls deliver() on the channel. */
    public function handle(): void
    {
        $name     = (string) ($this->data['channel'] ?? '');
        $prepared = $this->data['prepared'] ?? null;
        $channel  = notifier::channel($name);

        if (!$channel instanceof queueable_channel || !is_array($prepared)) {
            throw new \RuntimeException("Canal [{$name}] não entrega pela fila.");
        }

        $channel->deliver($prepared);
    }
}
