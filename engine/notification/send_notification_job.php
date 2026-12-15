<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;

/**
 * Delivers one notification channel through the queue when $queue = true. One job
 * per channel: if the webhook fails and goes back on the queue, the database row
 * is not written again.
 *
 * Payload: ['channel' => 'webhook', 'prepared' => [...]] — data only.
 */
final class send_notification_job extends job
{
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    /**
     * The channel can ask for different tries and delays (webhook: 'tries' and
     * 'backoff' on the prepared delivery). The worker builds the job again on every
     * attempt, so this applies to all of them.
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
     * Queues a channel's prepared delivery.
     *
     * @param array<string, mixed> $prepared
     */
    public static function push_for(string $channel, array $prepared, notification $notification): bool
    {
        $job        = new self(['channel' => $channel, 'prepared' => $prepared]);
        $job->queue = $notification->onQueue;

        return queue::push($job, $notification->delay);
    }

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
