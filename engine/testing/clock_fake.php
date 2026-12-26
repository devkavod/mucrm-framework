<?php

namespace MUCRM\engine\testing;

use DateTimeInterface;
use MUCRM\engine\support\clock;

/**
 * Controls the framework's clock in tests: stops it or moves it (cron, locks and cache use it).
 *
 *   clock_fake::freeze('2026-12-12 10:00:00');
 *   clock_fake::travel(60);
 *   clock_fake::clear();
 */
final class clock_fake
{
    /** Stops the clock at this moment. */
    public static function freeze(int|DateTimeInterface|string $at): void
    {
        clock::freeze($at);
    }

    /** Moves the clock by this many seconds. */
    public static function travel(int $seconds): void
    {
        clock::travel($seconds);
    }

    /** Goes back to the real time. */
    public static function clear(): void
    {
        clock::unfreeze();
    }

    /** Current time of the clock (Unix seconds). */
    public static function now(): int
    {
        return clock::now();
    }
}
