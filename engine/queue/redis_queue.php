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
final class redis_queue implements queue_driver, manages_failed_jobs, reports_queue_stats
{
    private string $connection;

    /** Cliente fixo (testes); null usa redis_connection. */
    private ?\Redis $client;

    public function __construct(string $connection = 'default', ?\Redis $client = null)
    {
        $this->connection = $connection !== '' ? $connection : 'default';
        $this->client     = $client;
    }

    private function redis(): \Redis
    {
        return $this->client ?? redis_connection::client($this->connection);
    }

    public function push(job $job, int $delay = 0): bool
    {
        $redis = $this->redis();
        $queue = $job->queue !== '' ? $job->queue : 'default';

        $signature = null;

        if ($job->unique) {
            $signature = $job->signature();
            $uniqueKey = 'mucrm:queue:unique:' . $signature;

            // SET NX: só grava se a chave ainda não existir (job único). No phpredis o
            // NX vai como valor da lista (['nx']); ['nx' => true] é ignorado e a chave
            // seria sobrescrita.
            if (!$redis->set($uniqueKey, '1', ['nx'])) {
                return false;
            }
        }

        $body = queue::serialize_job($job);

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

            $redis->rPush(self::FAILED_KEY, (string) $failed);
            $this->delete($jobRow);

            log::error('Job ' . ($jobRow->id ?? '?') . ' movido para mucrm:queue:failed.');

            return true;
        } catch (Throwable $e) {
            log::error('Erro ao mover o job Redis para falha: ' . $e->getMessage());

            return false;
        }
    }

    // ─── Estatísticas (/up e /metrics) ───────────────────────────────────────

    /**
     * Jobs por fila. Os agendados que já venceram contam como prontos: sem worker
     * rodando, ninguém os move para a lista, mas eles já estão atrasados.
     */
    public function stats(): array
    {
        $redis = $this->redis();
        $now   = time();
        $stats = [];

        foreach ($this->queues_with_jobs($redis) as $queue) {
            $ready   = (int) $redis->lLen($this->ready_key($queue));
            $overdue = (int) $redis->zCount($this->delayed_key($queue), '-inf', (string) $now);
            $delayed = (int) $redis->zCard($this->delayed_key($queue)) - $overdue;
            $oldest  = null;

            // O primeiro da lista é o que entrou primeiro (rPush/lPop).
            $head = $redis->lRange($this->ready_key($queue), 0, 0);

            if (is_array($head) && isset($head[0])) {
                $row    = json_decode((string) $head[0], true);
                $oldest = is_array($row) && isset($row['available_at']) ? (int) $row['available_at'] : null;
            }

            if ($overdue > 0) {
                $first = $redis->zRangeByScore($this->delayed_key($queue), '-inf', (string) $now, ['limit' => [0, 1]]);
                $row   = is_array($first) && isset($first[0]) ? json_decode((string) $first[0], true) : null;

                if (is_array($row) && isset($row['available_at'])) {
                    $oldest = $oldest === null ? (int) $row['available_at'] : min($oldest, (int) $row['available_at']);
                }
            }

            $stats[$queue] = [
                'size'               => $ready + $overdue,
                'delayed'            => max(0, $delayed),
                'reserved'           => (int) $redis->hLen($this->reserved_key($queue)),
                'oldest_age_seconds' => $oldest !== null ? max(0, $now - $oldest) : 0,
            ];
        }

        ksort($stats);

        return $stats;
    }

    /**
     * Filas com alguma chave (pronta, agendada ou em processamento).
     *
     * @return list<string>
     */
    private function queues_with_jobs(\Redis $redis): array
    {
        $keys   = $redis->keys('mucrm:queue:*');
        $queues = [];

        foreach (is_array($keys) ? $keys : [] as $key) {
            if ($key === self::FAILED_KEY) {
                continue;
            }

            if (preg_match('/^mucrm:queue:([^:]+)(?::delayed|:reserved)?$/', (string) $key, $m) && $m[1] !== 'unique') {
                $queues[] = $m[1];
            }
        }

        return array_values(array_unique($queues));
    }

    // ─── Jobs falhos (lista mucrm:queue:failed) ──────────────────────────────

    private const FAILED_KEY = 'mucrm:queue:failed';

    public function failed_jobs(int $limit = 50): array
    {
        // rPush grava no fim: o mais recente é o último da lista.
        $rows = array_reverse(array_column($this->failed_entries(), 'row'));

        return $limit > 0 ? array_slice($rows, 0, $limit) : $rows;
    }

    public function find_failed(string $id): ?object
    {
        return $this->failed_entry($id)['row'] ?? null;
    }

    public function retry_failed(string $id): bool
    {
        $entry = $this->failed_entry($id);

        if ($entry === null) {
            return false;
        }

        $redis = $this->redis();

        // Tira da lista antes de enfileirar: dois operadores no mesmo id não duplicam o job.
        if ((int) $redis->lRem(self::FAILED_KEY, $entry['raw'], 1) < 1) {
            return false;
        }

        $row   = $entry['row'];
        $queue = (string) ($row->queue ?? 'default');

        $ready = json_encode([
            'id'           => bin2hex(random_bytes(16)),
            'queue'        => $queue,
            'payload'      => (string) ($row->payload ?? ''),
            'signature'    => null,
            'attempts'     => 0,
            'available_at' => time(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $redis->rPush($this->ready_key($queue), (string) $ready);

        return true;
    }

    public function forget_failed(string $id): bool
    {
        $entry = $this->failed_entry($id);

        if ($entry === null) {
            return false;
        }

        return (int) $this->redis()->lRem(self::FAILED_KEY, $entry['raw'], 1) > 0;
    }

    public function flush_failed(?int $before = null): int
    {
        $redis = $this->redis();

        if ($before === null) {
            $count = (int) $redis->lLen(self::FAILED_KEY);
            $redis->del(self::FAILED_KEY);

            return $count;
        }

        $cutoff = date('Y-m-d\TH:i:s', $before);
        $count  = 0;

        foreach ($this->failed_entries() as $entry) {
            $failedAt = str_replace(' ', 'T', (string) ($entry['row']->failed_at ?? ''));

            if ($failedAt !== '' && $failedAt < $cutoff) {
                $count += (int) $redis->lRem(self::FAILED_KEY, $entry['raw'], 1);
            }
        }

        return $count;
    }

    /**
     * Itens da lista de falhas: o JSON cru (para o lRem) e o objeto decodificado.
     * Falhas antigas sem id ganham o md5 do JSON como id.
     *
     * @return list<array{raw: string, row: object}>
     */
    private function failed_entries(): array
    {
        $items   = $this->redis()->lRange(self::FAILED_KEY, 0, -1);
        $entries = [];

        foreach (is_array($items) ? $items : [] as $raw) {
            $data = json_decode((string) $raw, true);

            if (!is_array($data)) {
                continue;
            }

            if (!isset($data['id']) || $data['id'] === '') {
                $data['id'] = md5((string) $raw);
            }

            $entries[] = ['raw' => (string) $raw, 'row' => (object) $data];
        }

        return $entries;
    }

    /**
     * @return array{raw: string, row: object}|null
     */
    private function failed_entry(string $id): ?array
    {
        foreach ($this->failed_entries() as $entry) {
            if ((string) $entry['row']->id === $id) {
                return $entry;
            }
        }

        return null;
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
            // mucrm:queue:failed é a lista de falhas, não uma fila: o worker não pode consumi-la.
            if (preg_match('/^mucrm:queue:([^:]+)$/', (string) $key, $m) && $key !== self::FAILED_KEY) {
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

            // Dois workers podem achar o mesmo job abandonado ao mesmo tempo. Só quem
            // conseguir tirá-lo do hash devolve à fila; senão ele rodaria duas vezes.
            $removed = (int) $redis->hDel($this->reserved_key($queue), (string) $id);
            $redis->zRem($this->reserved_index_key($queue), (string) $id);

            if ($removed > 0) {
                $redis->rPush($this->ready_key($queue), $raw);
            }
        }
    }
}
