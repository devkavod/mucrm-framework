<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\queue_driver;

/**
 * Replaces the queue in tests: keeps the jobs in memory. They do not run.
 *
 *   queue_fake::fake();
 *   MeuJob::dispatch(['x' => 1]);
 *   queue_fake::assert_pushed(MeuJob::class);
 *   queue_fake::clear();
 */
final class queue_fake implements queue_driver
{
    /** @var list<array{job: job, delay: int}> */
    private array $pushed = [];

    private static ?queue_driver $previous = null;

    private static ?self $active = null;

    /** Starts keeping the jobs in memory. */
    public static function fake(): self
    {
        self::$previous = queue::current_driver();

        $fake = new self();
        self::$active = $fake;
        queue::set_driver($fake);

        return $fake;
    }

    /** Is the fake on? */
    public static function active(): bool
    {
        return self::$active !== null;
    }

    /** Forgets the jobs and goes back to the real queue. */
    public static function clear(): void
    {
        queue::set_driver(self::$previous);
        self::$previous = null;
        self::$active   = null;
    }

    /** The fake in use, or null. */
    public static function instance(): ?self
    {
        return self::$active;
    }

    /** Keeps the job in the list. */
    public function push(job $job, int $delay = 0): bool
    {
        $this->pushed[] = ['job' => $job, 'delay' => $delay];

        return true;
    }

    /** There is never a job to run. */
    public function reserve(?string $queueName): ?object
    {
        return null;
    }

    /** Does nothing. */
    public function delete(object $jobRow): void
    {
    }

    /** Does nothing. */
    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
    }

    /** Does nothing. */
    public function fail(object $jobRow, string $error): bool
    {
        return true;
    }

    /**
     * @return list<array{job: job, delay: int}>
     */
    public static function pushed(): array
    {
        return self::$active?->pushed ?? [];
    }

    /** Fails if no job of this class went to the queue. With $callback, it also has to return true. */
    public static function assert_pushed(string $jobClass, ?callable $callback = null): void
    {
        foreach (self::pushed() as $entry) {
            if (get_class($entry['job']) !== $jobClass) {
                continue;
            }

            if ($callback === null || $callback($entry['job'], $entry['delay'])) {
                return;
            }
        }

        throw new \RuntimeException("Nenhum job {$jobClass} foi enfileirado.");
    }

    /** Fails if the number of jobs is different. */
    public static function assert_pushed_count(int $count): void
    {
        $actual = count(self::pushed());

        if ($actual !== $count) {
            throw new \RuntimeException("Esperava {$count} job(s) enfileirado(s), gravou {$actual}.");
        }
    }

    /** Fails if any job went to the queue. */
    public static function assert_nothing_pushed(): void
    {
        self::assert_pushed_count(0);
    }
}
