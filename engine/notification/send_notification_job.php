<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;

/**
 * Entrega pela fila um canal de notificação com $queue = true. Um job por canal:
 * se o webhook falhar e voltar à fila, o registro no banco não é gravado de novo.
 *
 * Payload: ['channel' => 'webhook', 'prepared' => [...]] — só dados.
 */
final class send_notification_job extends job
{
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    /**
     * O canal pode pedir outras tentativas e esperas (o webhook: 'tries' e 'backoff'
     * no envio preparado). O worker monta o job de novo a cada tentativa, então vale
     * em todas.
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
     * Enfileira o envio preparado de um canal.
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
