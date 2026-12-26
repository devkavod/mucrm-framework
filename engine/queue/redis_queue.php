<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\log;
use MUCRM\engine\support\redis_connection;
use Throwable;

/**
 * Queue driver that keeps the jobs in Redis.
 *
 * Keys:
 *   mucrm:queues                 — names of all the queues
 *   mucrm:queue:{name}           — list of jobs ready to run (JSON)
 *   mucrm:queue:{name}:delayed   — jobs for later, sorted by the time they are due (unix)
 *   mucrm:queue:{name}:taking    — jobs leaving the ready list at this moment (see take())
 *   mucrm:queue:{name}:reserved  — running jobs: id → JSON
 *   mucrm:queue:{name}:reserved_at — running jobs: id → when the worker took it (unix)
 *   mucrm:queue:failed           — list of failed jobs
 *   mucrm:queue:unique:{sig}     — mark of a unique job, with the id of the job
 *
 * A job is always in one of these keys. Each move is a single command (LMOVE) or a group of
 * commands that Redis runs together (MULTI/EXEC), so a worker that dies at any point does
 * not lose the job.
 *
 * LMOVE needs Redis 6.2. On an older server, WATCH + MULTI/EXEC does the same work (EXEC does
 * nothing if another process changed the key after WATCH), but it is slower with many workers.
 */
final class redis_queue implements queue_driver, manages_failed_jobs, reports_queue_stats, extends_reservation
{
    private const QUEUES_KEY = 'mucrm:queues';

    /** How long the unique mark lasts after the job is due, in seconds. If something breaks, it ends by itself and the job can be queued again. */
    private const UNIQUE_SECONDS = 86400;

    /** A job stays in :taking for an instant. After this many seconds there, its worker died. */
    private const TAKING_SECONDS = 30;

    /** How long, in seconds, one worker may take to move due and abandoned jobs before another may do it. */
    private const JANITOR_SECONDS = 10;

    private string $connection;

    /** Fixed client (tests); null uses redis_connection. */
    private ?\Redis $client;

    /** Does the server have LMOVE? null = not tried yet. */
    private ?bool $hasLmove = null;

    /** @var array<string, int> Queue → when this process last checked its :taking list. */
    private array $takingCheckedAt = [];

    public function __construct(string $connection = 'default', ?\Redis $client = null)
    {
        $this->connection = $connection !== '' ? $connection : 'default';
        $this->client     = $client;
    }

    private function redis(): \Redis
    {
        return $this->client ?? redis_connection::client($this->connection);
    }

    /**
     * Puts the job on the queue, available after $delay seconds.
     *
     * @return bool false if a job marked as $unique is already there.
     */
    public function push(job $job, int $delay = 0): bool
    {
        $redis = $this->redis();
        $queue = $job->queue !== '' ? $job->queue : 'default';
        $delay = max(0, $delay);
        $id    = bin2hex(random_bytes(16));

        // Done before the unique mark: a job that cannot be stored must not leave the mark behind.
        $row = [
            'id'           => $id,
            'queue'        => $queue,
            'payload'      => self::encode(queue::serialize_job($job)),
            'signature'    => $job->unique ? $job->signature() : null,
            'attempts'     => 0,
            'available_at' => time() + $delay,
        ];

        $encoded = self::encode($row);

        if ($job->unique) {
            // NX: Redis only writes if the key does not exist (unique job). It must be a list
            // value: ['nx' => true] is ignored, and the key would be overwritten.
            if (!$redis->set(self::unique_key($row['signature']), $id, ['nx', 'ex' => self::UNIQUE_SECONDS + $delay])) {
                return false;
            }
        }

        $redis->multi();
        $redis->sAdd(self::QUEUES_KEY, $queue);

        if ($delay > 0) {
            $redis->zAdd($this->delayed_key($queue), (float) $row['available_at'], $encoded);
        } else {
            $redis->rPush($this->ready_key($queue), $encoded);
        }

        $redis->exec();

        return true;
    }

    /**
     * Takes the next job, or returns null. If Redis closed the connection, connects again and
     * tries once more. When that fails too, the error goes up and the worker exits.
     */
    public function reserve(?string $queueName): ?object
    {
        return $this->with_reconnect(fn (): ?object => $this->reserve_next($queueName));
    }

    /**
     * Runs the callback. If the connection was closed, connects again and runs it once more.
     * Only for work that can run twice without harm: a job that was taken but never reached this
     * process waits in :taking, and a job no longer held by this worker is left alone.
     * push() does not use it, because it could queue the job twice.
     */
    private function with_reconnect(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (\RedisException $e) {
            if ($this->client !== null) {
                throw $e;
            }

            log::warning('A conexão da fila com o Redis caiu; abrindo outra: ' . $e->getMessage());
            redis_connection::forget($this->connection);

            return $callback();
        }
    }

    private function reserve_next(?string $queueName): ?object
    {
        $redis = $this->redis();
        $queues = $queueName !== null ? [$queueName] : $this->known_queues($redis);

        foreach ($queues as $queue) {
            $this->requeue_due_jobs($redis, $queue);

            $job = $this->take($redis, $queue);

            if ($job !== null) {
                return $job;
            }
        }

        return null;
    }

    /**
     * Takes the first job of the ready list and marks it as running.
     *
     * LMOVE moves it to :taking in one step, so only one worker gets it. Then MULTI/EXEC
     * moves it from :taking to the running jobs. If the worker dies between the two, the
     * job stays in :taking, and requeue_taking() puts it back on the queue.
     */
    private function take(\Redis $redis, string $queue): ?object
    {
        while (true) {
            $raw = $this->move_to_taking($redis, $queue);

            if ($raw === null) {
                return null;
            }

            $data = json_decode($raw, true);

            if (is_array($data) && isset($data['id'], $data['payload'])) {
                break;
            }

            log::error('Item inválido descartado da fila ' . $queue . '.');
            $redis->lRem($this->taking_key($queue), $raw, 1);
        }

        $data['attempts'] = (int) ($data['attempts'] ?? 0) + 1;
        $data['queue']    = $data['queue'] ?? $queue;

        $redis->multi();
        $redis->hSet($this->reserved_key($queue), (string) $data['id'], self::encode($data));
        $redis->zAdd($this->reserved_index_key($queue), (float) time(), (string) $data['id']);
        $redis->lRem($this->taking_key($queue), $raw, 1);
        $redis->exec();

        return (object) $data;
    }

    /** Moves the first ready job to :taking and returns its JSON; null when the queue is empty. */
    private function move_to_taking(\Redis $redis, string $queue): ?string
    {
        if ($this->hasLmove !== false) {
            $redis->clearLastError();
            $raw = $redis->lMove($this->ready_key($queue), $this->taking_key($queue), 'LEFT', 'RIGHT');

            if ($this->hasLmove === null) {
                $this->hasLmove = stripos((string) $redis->getLastError(), 'unknown command') === false;
            }

            if ($this->hasLmove) {
                return is_string($raw) && $raw !== '' ? $raw : null;
            }
        }

        // Redis older than 6.2: EXEC does nothing if someone changed the list after WATCH.
        while (true) {
            $redis->watch($this->ready_key($queue));
            $raw = $redis->lIndex($this->ready_key($queue), 0);

            if (!is_string($raw)) {
                $redis->unwatch();

                return null;
            }

            $redis->multi();
            $redis->lPop($this->ready_key($queue));
            $redis->rPush($this->taking_key($queue), $raw);

            if ($redis->exec()) {
                return $raw;
            }

            usleep(random_int(0, 1000));
        }
    }

    /** Holds the job for $seconds from now, so no other worker takes it. */
    public function extend(object $jobRow, int $seconds): void
    {
        $this->with_reconnect(fn () => $this->extend_reserved($jobRow, $seconds));
    }

    private function extend_reserved(object $jobRow, int $seconds): void
    {
        if (!$this->owns($jobRow)) {
            return;
        }

        // The reservation ends retry_after seconds after the time stored here. So it receives
        // the time that makes it end exactly $seconds from now.
        $this->redis()->zAdd(
            $this->reserved_index_key((string) ($jobRow->queue ?? 'default')),
            (float) (time() + $seconds - queue::retry_after()),
            (string) $jobRow->id
        );
    }

    /**
     * Is the job still held by this worker? The attempts go up each time a job is taken, so a
     * different number means the time ran out and another worker took it.
     */
    private function owns(object $jobRow): bool
    {
        $raw  = $this->redis()->hGet($this->reserved_key((string) ($jobRow->queue ?? 'default')), (string) $jobRow->id);
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) && (int) ($data['attempts'] ?? 0) === (int) ($jobRow->attempts ?? 0);
    }

    /** Removes a finished job from the queue. */
    public function delete(object $jobRow): void
    {
        $this->with_reconnect(fn () => $this->delete_reserved($jobRow));
    }

    private function delete_reserved(object $jobRow): void
    {
        if (!$this->owns($jobRow)) {
            return;
        }

        $redis      = $this->redis();
        $clearsMark = $this->has_unique_mark($jobRow);

        $redis->multi();
        $this->forget_reservation($redis, $jobRow, $clearsMark);
        $redis->exec();
    }

    /** Commands (inside a MULTI) that remove the job from the running jobs. */
    private function forget_reservation(\Redis $redis, object $jobRow, bool $clearsMark): void
    {
        $queue = (string) ($jobRow->queue ?? 'default');

        $redis->hDel($this->reserved_key($queue), (string) ($jobRow->id ?? ''));
        $redis->zRem($this->reserved_index_key($queue), (string) ($jobRow->id ?? ''));

        if ($clearsMark) {
            $redis->del(self::unique_key((string) $jobRow->signature));
        }
    }

    /** Does the unique mark belong to this job? ('1' is a mark without the job id, also accepted.) */
    private function has_unique_mark(object $jobRow): bool
    {
        if (empty($jobRow->signature)) {
            return false;
        }

        return in_array((string) $this->redis()->get(self::unique_key((string) $jobRow->signature)), [(string) $jobRow->id, '1'], true);
    }

    /** Puts the job back on the queue, to run again after $delaySeconds seconds. */
    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
        $this->with_reconnect(fn () => $this->release_reserved($jobRow, $delaySeconds, $error));
    }

    private function release_reserved(object $jobRow, int $delaySeconds, string $error): void
    {
        $redis = $this->redis();
        $queue = (string) ($jobRow->queue ?? 'default');
        $id    = (string) $jobRow->id;

        if (!$this->owns($jobRow)) {
            log::warning("O job {$id} não voltou para a fila: outro worker já o pegou (reserva vencida).");

            return;
        }

        $delay = max(0, $delaySeconds);

        $data                 = (array) $jobRow;
        $data['last_error']   = mb_strcut($error, 0, 4000, 'UTF-8');
        $data['available_at'] = time() + $delay;

        $encoded = self::encode($data);
        $isMine  = $this->has_unique_mark($jobRow);

        $redis->multi();
        $redis->sAdd(self::QUEUES_KEY, $queue);
        $this->forget_reservation($redis, $jobRow, false);

        if ($delay > 0) {
            $redis->zAdd($this->delayed_key($queue), (float) $data['available_at'], $encoded);
        } else {
            $redis->rPush($this->ready_key($queue), $encoded);
        }

        if ($isMine) {
            $redis->expire(self::unique_key((string) $jobRow->signature), self::UNIQUE_SECONDS + $delay);
        }

        $redis->exec();
    }

    /** Moves the job to the failed list. Returns false when it was not moved. */
    public function fail(object $jobRow, string $error): bool
    {
        try {
            $redis = $this->redis();

            $failed = self::encode([
                'id'        => $jobRow->id ?? null,
                'queue'     => $jobRow->queue ?? 'default',
                'payload'   => $jobRow->payload ?? '',
                'exception' => mb_strcut($error, 0, 4000, 'UTF-8'),
                'failed_at' => date('Y-m-d\TH:i:s'),
            ]);

            // Another worker holds the job now: this one must not change it.
            $reserved = $redis->hGet($this->reserved_key((string) ($jobRow->queue ?? 'default')), (string) ($jobRow->id ?? ''));

            if (is_string($reserved) && !$this->owns($jobRow)) {
                log::warning("O job {$jobRow->id} não foi movido para a lista de falhas: outro worker já o pegou (reserva vencida).");

                return false;
            }

            $clearsMark = $this->has_unique_mark($jobRow);

            $redis->multi();
            $redis->rPush(self::FAILED_KEY, $failed);
            $this->forget_reservation($redis, $jobRow, $clearsMark);
            $redis->exec();

            log::error('Job ' . ($jobRow->id ?? '?') . ' movido para mucrm:queue:failed.');

            return true;
        } catch (Throwable $e) {
            log::error('Erro ao mover o job Redis para falha: ' . $e->getMessage());

            return false;
        }
    }

    // Numbers of the queues (/up and /metrics)

    /**
     * For each queue: jobs ready to run, scheduled and running, and how long the oldest one waits.
     * Scheduled jobs that are already due count as ready: without a worker running, nobody
     * moves them to the ready list, but they are already late.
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

            // Jobs enter at the end of the list and leave from the start, so the first is the oldest.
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
     * Queues that have at least one job (ready, scheduled or running).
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

    /**
     * Failed jobs, newest first.
     *
     * @param int $limit Maximum items (0 = all).
     * @return list<object>
     */
    public function failed_jobs(int $limit = 50): array
    {
        // New failures go to the end of the list, so turn it around.
        $rows = array_reverse(array_column($this->failed_entries(), 'row'));

        return $limit > 0 ? array_slice($rows, 0, $limit) : $rows;
    }

    /** One failed job by id, or null. */
    public function find_failed(string $id): ?object
    {
        return $this->failed_entry($id)['row'] ?? null;
    }

    /** Puts the failed job back on its original queue. Returns false if the id does not exist. */
    public function retry_failed(string $id): bool
    {
        $redis = $this->redis();

        // If two people retry the same id at the same moment, EXEC only works for the first one.
        $redis->watch(self::FAILED_KEY);
        $entry = $this->failed_entry($id);

        if ($entry === null) {
            $redis->unwatch();

            return false;
        }

        $row   = $entry['row'];
        $queue = (string) ($row->queue ?? 'default');

        $ready = self::encode([
            'id'           => bin2hex(random_bytes(16)),
            'queue'        => $queue,
            'payload'      => (string) ($row->payload ?? ''),
            'signature'    => null,
            'attempts'     => 0,
            'available_at' => time(),
        ]);

        $redis->multi();
        $redis->lRem(self::FAILED_KEY, $entry['raw'], 1);
        $redis->sAdd(self::QUEUES_KEY, $queue);
        $redis->rPush($this->ready_key($queue), $ready);

        if ($redis->exec()) {
            return true;
        }

        // Someone else changed the list in the meantime: look again.
        return $this->retry_failed($id);
    }

    /** Deletes one failed job. Returns false if the id does not exist. */
    public function forget_failed(string $id): bool
    {
        $entry = $this->failed_entry($id);

        if ($entry === null) {
            return false;
        }

        return (int) $this->redis()->lRem(self::FAILED_KEY, $entry['raw'], 1) > 0;
    }

    /** Deletes failed jobs and returns how many. With $before (timestamp), only those that failed before it. */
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
     * Items of the failed list: the original JSON (needed to remove it with lRem) and the object.
     * A failure without an id gets one made from its JSON (md5).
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
     * One item of the failed list by id, or null.
     *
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

    private function taking_key(string $queue): string
    {
        return 'mucrm:queue:' . $queue . ':taking';
    }

    private static function unique_key(string $signature): string
    {
        return 'mucrm:queue:unique:' . $signature;
    }

    /** @param array<string, mixed> $data */
    private static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Names of all the queues, for a worker without --queue. push() writes each name in
     * mucrm:queues. Once an hour the job keys are read too, to find queues whose name
     * is missing there.
     *
     * @return list<string>
     */
    private function known_queues(\Redis $redis): array
    {
        if ($redis->set('mucrm:queues_scanned', '1', ['nx', 'ex' => 3600])) {
            foreach ($this->queues_with_jobs($redis) as $queue) {
                $redis->sAdd(self::QUEUES_KEY, $queue);
            }
        }

        $names = $redis->sMembers(self::QUEUES_KEY);
        $names = array_map('strval', is_array($names) ? $names : []);
        sort($names);

        return array_values(array_unique(['default', ...$names]));
    }

    /**
     * Puts back on the ready list the scheduled jobs that are due and the jobs whose worker
     * died.
     *
     * The lock only avoids doing the work twice. What stops two workers from putting the same job
     * back twice is WATCH: each one checks that the job is still there, and EXEC does nothing
     * if someone changed the key after that (the job waits for the next check).
     */
    private function requeue_due_jobs(\Redis $redis, string $queue): void
    {
        $due       = $redis->zRangeByScore($this->delayed_key($queue), '-inf', (string) time(), ['limit' => [0, 100]]);
        $abandoned = $redis->zRangeByScore($this->reserved_index_key($queue), '-inf', (string) (time() - queue::retry_after()), ['limit' => [0, 100]]);
        $taking    = $this->taking_items($redis, $queue);

        if (!$due && !$abandoned && $taking === []) {
            return;
        }

        $lock  = 'mucrm:queue_janitor:' . $queue;
        $token = bin2hex(random_bytes(8));

        if (!$redis->set($lock, $token, ['nx', 'ex' => self::JANITOR_SECONDS])) {
            return;
        }

        // Read again now that we have the lock: another worker may have just moved them.
        foreach ($redis->zRangeByScore($this->delayed_key($queue), '-inf', (string) time(), ['limit' => [0, 100]]) ?: [] as $item) {
            $redis->watch($this->delayed_key($queue));

            if ($redis->zScore($this->delayed_key($queue), $item) === false) {
                $redis->unwatch();

                continue;
            }

            $redis->multi();
            $redis->zRem($this->delayed_key($queue), $item);
            $redis->rPush($this->ready_key($queue), (string) $item);
            $redis->exec();
        }

        $this->requeue_abandoned($redis, $queue);
        $this->requeue_taking($redis, $queue, $taking);

        // Remove the lock only if it is still ours: it may have expired and belong to another worker.
        $redis->watch($lock);

        if ($redis->get($lock) !== $token) {
            $redis->unwatch();

            return;
        }

        $redis->multi();
        $redis->del($lock);
        $redis->exec();
    }

    /** Puts back the jobs held for longer than retry_after: their worker died while running them. */
    private function requeue_abandoned(\Redis $redis, string $queue): void
    {
        $cutoff = (string) (time() - queue::retry_after());
        $ids    = $redis->zRangeByScore($this->reserved_index_key($queue), '-inf', $cutoff, ['limit' => [0, 100]]);

        foreach ($ids ?: [] as $id) {
            $redis->watch([$this->reserved_key($queue), $this->reserved_index_key($queue)]);

            $raw   = $redis->hGet($this->reserved_key($queue), (string) $id);
            $score = $redis->zScore($this->reserved_index_key($queue), (string) $id);

            // The job was put back and taken again in the meantime: another worker is running it.
            if ($score === false || $score > (float) $cutoff) {
                $redis->unwatch();

                continue;
            }

            if (!is_string($raw) || $raw === '') {
                $redis->unwatch();
                $redis->zRem($this->reserved_index_key($queue), (string) $id);

                continue;
            }

            $redis->multi();
            $redis->hDel($this->reserved_key($queue), (string) $id);
            $redis->zRem($this->reserved_index_key($queue), (string) $id);
            $redis->rPush($this->ready_key($queue), $raw);
            $redis->exec();
        }
    }

    /**
     * Jobs in :taking. Each process checks only every few seconds, because it is almost always empty.
     *
     * @return list<string>
     */
    private function taking_items(\Redis $redis, string $queue): array
    {
        if (time() - ($this->takingCheckedAt[$queue] ?? 0) < 5) {
            return [];
        }

        $this->takingCheckedAt[$queue] = time();

        return $redis->lRange($this->taking_key($queue), 0, -1) ?: [];
    }

    /**
     * Puts back the jobs left in :taking by a worker that died. The job does not say when it got
     * there, so the first check only writes a note (which expires by itself). If the job is
     * still there TAKING_SECONDS later, it goes back to the queue.
     *
     * @param list<string> $items
     */
    private function requeue_taking(\Redis $redis, string $queue, array $items): void
    {
        foreach ($items as $raw) {
            $note = 'mucrm:queue_taking:' . $queue . ':' . md5($raw);

            if ($redis->set($note, (string) time(), ['nx', 'ex' => 3600])) {
                continue;
            }

            if (time() - (int) $redis->get($note) < self::TAKING_SECONDS) {
                continue;
            }

            $redis->del($note);
            $redis->watch($this->taking_key($queue));

            // The job already left :taking normally: there is nothing to put back.
            if (!in_array($raw, $redis->lRange($this->taking_key($queue), 0, -1) ?: [], true)) {
                $redis->unwatch();

                continue;
            }

            $redis->multi();
            $redis->lRem($this->taking_key($queue), $raw, 1);
            $redis->rPush($this->ready_key($queue), $raw);
            $redis->exec();
        }
    }
}
