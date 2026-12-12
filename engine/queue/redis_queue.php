<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\log;
use MUCRM\engine\support\redis_connection;
use Throwable;

/**
 * Driver de fila no Redis (listas + zset de delayed).
 *
 * Chaves:
 *   mucrm:queue:{name}           — lista de jobs prontos (JSON)
 *   mucrm:queue:{name}:delayed   — zset score = available_at (unix)
 *   mucrm:queue:{name}:reserved  — hash id → JSON enquanto processa
 *   mucrm:queue:failed           — lista de falhas
 *   mucrm:queue:unique:{sig}     — marca de job único
 */
final class redis_queue implements queue_driver
{
    private string $connection;

    public function __construct(string $connection = 'default')
    {
        $this->connection = $connection !== '' ? $connection : 'default';
    }

    private function redis(): \Redis
    {
        return redis_connection::client($this->connection);
    }

    public function push(job $job, int $delay = 0): bool
    {
        $redis = $this->redis();
        $queue = $job->queue !== '' ? $job->queue : 'default';

        $signature = null;

        if ($job->unique) {
            $signature = $job->signature();
            $uniqueKey = 'mucrm:queue:unique:' . $signature;

            // set nx: só grava se a chave ainda não existir (job único).
            if (!$redis->set($uniqueKey, '1', ['nx' => true])) {
                return false;
            }
        }

        $body = [
            'job'        => get_class($job),
            'data'       => $job->payload(),
            'tries'      => $job->tries,
            'created_at' => time(),
        ];

        $request_id = \MUCRM\engine\support\request_context::id();

        if ($request_id !== null) {
            $body['request_id'] = $request_id;
        }

        $body['mac'] = queue::sign_payload($body);

        $id = bin2hex(random_bytes(16));

        $row = [
            'id'         => $id,
            'queue'      => $queue,
            'payload'    => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'signature'  => $signature,
            'attempts'   => 0,
            'available_at' => time() + max(0, $delay),
        ];

        $encoded = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($delay > 0) {
            $redis->zAdd($this->delayed_key($queue), (float) $row['available_at'], (string) $encoded);
        } else {
            $redis->rPush($this->ready_key($queue), (string) $encoded);
        }

        return true;
    }

    public function reserve(?string $queueName): ?object
    {
        $redis = $this->redis();
        $queues = $queueName !== null ? [$queueName] : $this->known_queues($redis);

        foreach ($queues as $queue) {
            $this->promote_delayed($redis, $queue);
            $this->release_stale_reserved($redis, $queue);

            $raw = $redis->lPop($this->ready_key($queue));

            if (!is_string($raw) || $raw === '') {
                continue;
            }

            $data = json_decode($raw, true);

            if (!is_array($data) || !isset($data['id'], $data['payload'])) {
                continue;
            }

            $data['attempts'] = (int) ($data['attempts'] ?? 0) + 1;
            $data['queue']    = $data['queue'] ?? $queue;

            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $redis->hSet($this->reserved_key($queue), (string) $data['id'], (string) $encoded);
            $redis->zAdd($this->reserved_index_key($queue), (float) time(), (string) $data['id']);

            return (object) $data;
        }

        return null;
    }

    public function delete(object $jobRow): void
    {
        $redis = $this->redis();
        $queue = (string) ($jobRow->queue ?? 'default');
        $id    = (string) $jobRow->id;

        $redis->hDel($this->reserved_key($queue), $id);
        $redis->zRem($this->reserved_index_key($queue), $id);

        if (!empty($jobRow->signature)) {
            $redis->del('mucrm:queue:unique:' . $jobRow->signature);
        }
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
        $redis = $this->redis();
        $queue = (string) ($jobRow->queue ?? 'default');
        $id    = (string) $jobRow->id;

        $raw = $redis->hGet($this->reserved_key($queue), $id);

        if (!is_string($raw) || $raw === '') {
            $raw = json_encode([
                'id'        => $id,
                'queue'     => $queue,
                'payload'   => $jobRow->payload ?? '',
                'signature' => $jobRow->signature ?? null,
                'attempts'  => (int) ($jobRow->attempts ?? 0),
            ]);
        }

        $data = json_decode((string) $raw, true) ?: [];
        $data['attempts'] = (int) ($jobRow->attempts ?? $data['attempts'] ?? 0);
        $data['last_error'] = substr($error, 0, 4000);
        $data['available_at'] = time() + max(0, $delaySeconds);

        $redis->hDel($this->reserved_key($queue), $id);
        $redis->zRem($this->reserved_index_key($queue), $id);

        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($delaySeconds > 0) {
            $redis->zAdd($this->delayed_key($queue), (float) $data['available_at'], (string) $encoded);
        } else {
            $redis->rPush($this->ready_key($queue), (string) $encoded);
        }
    }

    public function fail(object $jobRow, string $error): bool
    {
        try {
            $redis = $this->redis();

            $failed = json_encode([
                'id'        => $jobRow->id ?? null,
                'queue'     => $jobRow->queue ?? 'default',
                'payload'   => $jobRow->payload ?? '',
                'exception' => substr($error, 0, 4000),
                'failed_at' => date('Y-m-d\TH:i:s'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $redis->rPush('mucrm:queue:failed', (string) $failed);
            $this->delete($jobRow);

            log::error('Job ' . ($jobRow->id ?? '?') . ' movido para mucrm:queue:failed.');

            return true;
        } catch (Throwable $e) {
            log::error('Erro ao mover o job Redis para falha: ' . $e->getMessage());

            return false;
        }
    }

    private function ready_key(string $queue): string
    {
        return 'mucrm:queue:' . $queue;
    }

    private function delayed_key(string $queue): string
    {
        return 'mucrm:queue:' . $queue . ':delayed';
    }

    private function reserved_key(string $queue): string
    {
        return 'mucrm:queue:' . $queue . ':reserved';
    }

    private function reserved_index_key(string $queue): string
    {
        return 'mucrm:queue:' . $queue . ':reserved_at';
    }

    /**
     * @return list<string>
     */
    private function known_queues(\Redis $redis): array
    {
        $queues = ['default'];
        $keys   = $redis->keys('mucrm:queue:*');

        if (!is_array($keys)) {
            return $queues;
        }

        foreach ($keys as $key) {
            if (preg_match('/^mucrm:queue:([^:]+)$/', (string) $key, $m)) {
                $queues[] = $m[1];
            }
        }

        return array_values(array_unique($queues));
    }

    private function promote_delayed(\Redis $redis, string $queue): void
    {
        $now = (string) time();
        $items = $redis->zRangeByScore($this->delayed_key($queue), '-inf', $now);

        if (!is_array($items) || $items === []) {
            return;
        }

        foreach ($items as $item) {
            if ($redis->zRem($this->delayed_key($queue), $item) > 0) {
                $redis->rPush($this->ready_key($queue), (string) $item);
            }
        }
    }

    private function release_stale_reserved(\Redis $redis, string $queue): void
    {
        $cutoff = (string) (time() - 90);
        $ids = $redis->zRangeByScore($this->reserved_index_key($queue), '-inf', $cutoff);

        if (!is_array($ids) || $ids === []) {
            return;
        }

        foreach ($ids as $id) {
            $raw = $redis->hGet($this->reserved_key($queue), (string) $id);

            if (!is_string($raw) || $raw === '') {
                $redis->zRem($this->reserved_index_key($queue), (string) $id);
                continue;
            }

            $redis->hDel($this->reserved_key($queue), (string) $id);
            $redis->zRem($this->reserved_index_key($queue), (string) $id);
            $redis->rPush($this->ready_key($queue), $raw);
        }
    }
}
