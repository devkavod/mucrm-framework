<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\releases_locks;
use MUCRM\engine\cache\store;
use MUCRM\engine\support\log;

/**
 * Progress of a batch (a group of jobs): how many finished, how many failed, whether it is over.
 * The numbers are kept in the cache store (file or redis), not in the queue table.
 *
 *   $lote = queue::batch([$a, $b, $c])->name('import')->dispatch();
 *   batch::find($lote->id())->pending();
 *
 * then(), catch() and finally() (see pending_batch) receive jobs. They are kept here, signed
 * like the ones on the queue, and go on the queue when the batch gets to that point.
 */
final class batch
{
    private const TTL = 604800; // 7 days

    /** How long the batch lock lasts, in seconds. If the process dies, the lock ends by itself. */
    private const LOCK_SECONDS = 5;

    private static ?store $store = null;

    /**
     * @param array{id: string, name: string, total: int, pending: int, finished: int, failed: int, created_at: int, callbacks?: array<string, array<string, mixed>>} $state
     */
    public function __construct(private array $state)
    {
    }

    /** The cache store where the batches are kept. */
    public static function store(): store
    {
        return self::$store ??= cache_manager::store('queue_batch');
    }

    /** Changes the store (tests). null goes back to the default one. */
    public static function set_store(?store $store): void
    {
        self::$store = $store;
    }

    /** Cache key of the batch with this id. */
    public static function cache_key(string $id): string
    {
        return 'queue:batch:' . $id;
    }

    /**
     * Creates the batch record before the jobs are queued.
     *
     * @param array<string, job> $callbacks 'then', 'catch' and 'finally' => job to queue.
     */
    public static function create(string $id, string $name, int $total, array $callbacks = []): self
    {
        $total = max(0, $total);

        $state = [
            'id'         => $id,
            'name'       => $name,
            'total'      => $total,
            'pending'    => $total,
            'finished'   => 0,
            'failed'     => 0,
            'created_at' => time(),
        ];

        foreach ($callbacks as $moment => $job) {
            $state['callbacks'][$moment] = queue::sign(queue::pack_job($job));
        }

        self::store()->set_seconds(self::cache_key($id), $state, self::TTL);

        return new self($state);
    }

    /** The batch with this id, or null if it does not exist or has expired. */
    public static function find(string $id): ?self
    {
        $raw = self::store()->get(self::cache_key($id));

        if (!is_array($raw) || !isset($raw['id'], $raw['total'])) {
            return null;
        }

        return new self([
            'id'         => (string) $raw['id'],
            'name'       => (string) ($raw['name'] ?? ''),
            'total'      => (int) $raw['total'],
            'pending'    => (int) ($raw['pending'] ?? 0),
            'finished'   => (int) ($raw['finished'] ?? 0),
            'failed'     => (int) ($raw['failed'] ?? 0),
            'created_at' => (int) ($raw['created_at'] ?? 0),
            'callbacks'  => is_array($raw['callbacks'] ?? null) ? $raw['callbacks'] : [],
        ]);
    }

    /**
     * A job in the batch finished successfully.
     */
    public static function record_finished(string $id): void
    {
        self::mutate($id, static function (array &$state): void {
            $state['finished']++;
            $state['pending'] = max(0, (int) $state['pending'] - 1);
        });
    }

    /**
     * A job in the batch failed for good (it used up $tries).
     */
    public static function record_failed(string $id): void
    {
        self::mutate($id, static function (array &$state): void {
            $state['failed']++;
            $state['pending'] = max(0, (int) $state['pending'] - 1);
        });
    }

    /**
     * A failed job of the batch went back on the queue (jobs:retry): it is pending again.
     */
    public static function record_retried(string $id): void
    {
        self::mutate($id, static function (array &$state): void {
            if ((int) $state['failed'] > 0) {
                $state['failed']--;
                $state['pending']++;
            }
        });
    }

    /**
     * A job of the batch was not queued (a unique job that was already there): it will
     * never finish, so it does not count.
     */
    public static function record_refused(string $id): void
    {
        self::mutate($id, static function (array &$state): void {
            $state['total']   = max(0, (int) $state['total'] - 1);
            $state['pending'] = max(0, (int) $state['pending'] - 1);
        });
    }

    /**
     * Changes the batch's numbers with the batch locked, so no other process writes at the same time.
     *
     * @param callable(array): void $callback
     */
    private static function mutate(string $id, callable $callback): void
    {
        // Several workers can finish jobs of the same batch at the same moment. Without the lock,
        // two of them would read "finished = 10", both would write 11, and one job would not be counted.
        $owner  = bin2hex(random_bytes(8));
        $locked = self::lock($id, $owner);
        $due    = [];

        try {
            $found = self::find($id);

            if ($found === null) {
                return;
            }

            $state = $found->state;
            $callback($state);
            $due = self::take_due_callbacks($state);
            self::store()->set_seconds(self::cache_key($id), $state, self::TTL);
        } finally {
            if ($locked) {
                self::unlock($id, $owner);
            }
        }

        foreach ($due as $item) {
            if (!queue::verify_payload($item, (string) ($item['mac'] ?? ''))) {
                log::error("Lote {$id}: job de then/catch/finally com assinatura inválida, não foi para a fila.");

                continue;
            }

            queue::push(queue::unpack_job($item));
        }
    }

    /**
     * Takes from the state the jobs whose moment has come, so each one is queued only once.
     *
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    private static function take_due_callbacks(array &$state): array
    {
        $closed  = (int) $state['pending'] === 0;
        $failed  = (int) $state['failed'] > 0;
        $moments = ['catch' => $failed, 'then' => $closed && !$failed, 'finally' => $closed];
        $due     = [];

        foreach ($moments as $moment => $reached) {
            if ($reached && isset($state['callbacks'][$moment])) {
                $due[] = $state['callbacks'][$moment];
                unset($state['callbacks'][$moment]);
            }
        }

        return $due;
    }

    /**
     * Waits for the batch lock. The lock ends by itself after LOCK_SECONDS, so waiting a bit
     * longer than that is enough. If it still does not come, the caller writes without the
     * lock, which is better than not counting the job.
     */
    private static function lock(string $id, string $owner): bool
    {
        $deadline = microtime(true) + self::LOCK_SECONDS + 1;

        do {
            if (self::store()->add_seconds(self::lock_key($id), $owner, self::LOCK_SECONDS)) {
                return true;
            }

            usleep(2000);
        } while (microtime(true) < $deadline);

        return false;
    }

    /** Removes the lock only if it is ours: if ours expired, another process may have one now. */
    private static function unlock(string $id, string $owner): void
    {
        $store = self::store();

        if ($store instanceof releases_locks) {
            $store->forget_if(self::lock_key($id), $owner);
        } elseif ($store->get(self::lock_key($id)) === $owner) {
            $store->forget(self::lock_key($id));
        }
    }

    private static function lock_key(string $id): string
    {
        return self::cache_key($id) . ':lock';
    }

    /** Id of the batch, used in batch::find(). */
    public function id(): string
    {
        return $this->state['id'];
    }

    /** Name given with name(). */
    public function name(): string
    {
        return $this->state['name'];
    }

    /** How many jobs the batch has. */
    public function total(): int
    {
        return $this->state['total'];
    }

    /** How many jobs have not ended yet. */
    public function pending(): int
    {
        return $this->state['pending'];
    }

    /** How many jobs ended with success. */
    public function finished(): int
    {
        return $this->state['finished'];
    }

    /** How many jobs failed for good. */
    public function failed(): int
    {
        return $this->state['failed'];
    }

    /**
     * True when every job of the batch has already finished or failed.
     */
    public function closed(): bool
    {
        return $this->state['pending'] === 0;
    }

    /**
     * How much of the batch is done, from 0 to 100 (jobs that finished or failed).
     */
    public function progress(): float
    {
        $total = $this->state['total'];

        if ($total <= 0) {
            return 100.0;
        }

        $done = $this->state['finished'] + $this->state['failed'];

        return round(($done / $total) * 100, 2);
    }

    /**
     * Reads the numbers again from the store (the worker may have run more jobs since).
     */
    public function refresh(): self
    {
        $fresh = self::find($this->id());

        if ($fresh !== null) {
            $this->state = $fresh->state;
        }

        return $this;
    }
}
