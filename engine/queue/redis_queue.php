<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\log;
use MUCRM\engine\support\redis_connection;
use Throwable;

/**
 * Redis queue driver (lists + a delayed zset).
 *
 * Keys:
 *   mucrm:queue:{name}           — list of ready jobs (JSON)
 *   mucrm:queue:{name}:delayed   — zset, score = available_at (unix)
 *   mucrm:queue:{name}:reserved  — hash id → JSON while it runs
 *   mucrm:queue:failed           — failed-job list
 *   mucrm:queue:unique:{sig}     — unique-job mark
 */
final class redis_queue implements queue_driver, manages_failed_jobs, reports_queue_stats
{
    private string $connection;

    /** Fixed client (tests); null uses redis_connection. */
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

            // SET NX: writes only if the key is not there yet (unique job). In phpredis,
            // NX is a list value (['nx']); ['nx' => true] is ignored and the key
            // would be overwritten.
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

    // Stats (/up and /metrics)

    /**
     * Jobs per queue. Scheduled ones that are already due count as ready: with no
     * worker running, nobody moves them onto the list, but they are already late.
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

            // The first item on the list is the one that arrived first (rPush/lPop).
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
     * Queues that have any key (ready, scheduled or in progress).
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

    // Failed jobs (list mucrm:queue:failed)

    private const FAILED_KEY = 'mucrm:queue:failed';

    public function failed_jobs(int $limit = 50): array
    {
        // rPush writes at the end: the newest is the last item on the list.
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

        // Remove it from the list before queueing: two operators on the same id don't duplicate the job.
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
     * Items on the failed list: the raw JSON (for lRem) and the decoded object.
     * Old failures with no id get the JSON's md5 as their id.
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
            // mucrm:queue:failed is the failure list, not a queue: the worker must not consume it.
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

            // Two workers can find the same abandoned job at the same time. Only the one
            // that manages to take it off the hash puts it back; otherwise it would run twice.
            $removed = (int) $redis->hDel($this->reserved_key($queue), (string) $id);
            $redis->zRem($this->reserved_index_key($queue), (string) $id);

            if ($removed > 0) {
                $redis->rPush($this->ready_key($queue), $raw);
            }
        }
    }
}
