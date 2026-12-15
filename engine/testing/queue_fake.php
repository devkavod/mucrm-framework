<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\queue_driver;

/**
 * Stand-in for the queue: keeps jobs in memory and does not write to the database or Redis.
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

    public static function fake(): self
    {
        self::$previous = queue::current_driver();

        $fake = new self();
        self::$active = $fake;
        queue::set_driver($fake);

        return $fake;
    }

    public static function active(): bool
    {
        return self::$active !== null;
    }

    public static function clear(): void
    {
        queue::set_driver(self::$previous);
        self::$previous = null;
        self::$active   = null;
    }

    public static function instance(): ?self
    {
        return self::$active;
    }

    public function push(job $job, int $delay = 0): bool
    {
        $this->pushed[] = ['job' => $job, 'delay' => $delay];

        return true;
    }

    public function reserve(?string $queueName): ?object
    {
        return null;
    }

    public function delete(object $jobRow): void
    {
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
    }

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

    public static function assert_pushed_count(int $count): void
    {
        $actual = count(self::pushed());

        if ($actual !== $count) {
            throw new \RuntimeException("Esperava {$count} job(s) enfileirado(s), gravou {$actual}.");
        }
    }

    public static function assert_nothing_pushed(): void
    {
        self::assert_pushed_count(0);
    }
}
