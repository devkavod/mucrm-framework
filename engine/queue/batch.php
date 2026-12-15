<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Progress of a job batch (how many finished, how many failed, whether it closed).
 * State lives in the cache store (file or redis), not in the queue table.
 *
 *   $lote = queue::batch([$a, $b, $c])->name('import')->dispatch();
 *   batch::find($lote->id())->pending();
 */
final class batch
{
    private const TTL = 604800; // 7 days

    /** How long the batch lock lasts (if the process dies, it expires on its own). */
    private const LOCK_SECONDS = 5;

    private static ?store $store = null;

    /**
     * @param array{id: string, name: string, total: int, pending: int, finished: int, failed: int, created_at: int} $state
     */
    public function __construct(private array $state)
    {
    }

    public static function store(): store
    {
        return self::$store ??= cache_manager::store('queue_batch');
    }

    public static function set_store(?store $store): void
    {
        self::$store = $store;
    }

    public static function cache_key(string $id): string
    {
        return 'queue:batch:' . $id;
    }

    /**
     * Creates the batch record before the jobs are queued.
     */
    public static function create(string $id, string $name, int $total): self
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

        self::store()->set_seconds(self::cache_key($id), $state, self::TTL);

        return new self($state);
    }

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
     * @param callable(array): void $callback
     */
    private static function mutate(string $id, callable $callback): void
    {
        // Several workers finish jobs from the same batch at once: without the lock,
        // two of them read "finished = 10", both write 11, and one job drops out of the count.
        $locked = self::lock($id);

        try {
            $found = self::find($id);

            if ($found === null) {
                return;
            }

            $state = $found->state;
            $callback($state);
            self::store()->set_seconds(self::cache_key($id), $state, self::TTL);
        } finally {
            if ($locked) {
                self::store()->forget(self::lock_key($id));
            }
        }
    }

    /**
     * Waits for the batch lock. The lock expires in LOCK_SECONDS, so waiting a bit
     * longer than that is enough: if it still doesn't come, write without the lock
     * (better than losing the job's record).
     */
    private static function lock(string $id): bool
    {
        $deadline = microtime(true) + self::LOCK_SECONDS + 1;

        do {
            if (self::store()->add_seconds(self::lock_key($id), 1, self::LOCK_SECONDS)) {
                return true;
            }

            usleep(2000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private static function lock_key(string $id): string
    {
        return self::cache_key($id) . ':lock';
    }

    public function id(): string
    {
        return $this->state['id'];
    }

    public function name(): string
    {
        return $this->state['name'];
    }

    public function total(): int
    {
        return $this->state['total'];
    }

    public function pending(): int
    {
        return $this->state['pending'];
    }

    public function finished(): int
    {
        return $this->state['finished'];
    }

    public function failed(): int
    {
        return $this->state['failed'];
    }

    /**
     * True when no job in the batch is still pending.
     */
    public function closed(): bool
    {
        return $this->state['pending'] === 0;
    }

    /**
     * Percent 0–100 of jobs that have left pending (success or failure).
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
     * Reads the store again (useful after the worker has moved the batch forward).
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
