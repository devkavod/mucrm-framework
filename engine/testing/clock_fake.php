<?php

namespace MUCRM\engine\testing;

use DateTimeInterface;
use MUCRM\engine\support\clock;

/**
 * Stand-in for the clock: freezes or moves the engine's instant (cron, lock, cache).
 *
 *   clock_fake::freeze('2026-12-12 10:00:00');
 *   clock_fake::travel(60);
 *   clock_fake::clear();
 */
final class clock_fake
{
    public static function freeze(int|DateTimeInterface|string $at): void
    {
        clock::freeze($at);
    }

    public static function travel(int $seconds): void
    {
        clock::travel($seconds);
    }

    public static function clear(): void
    {
        clock::unfreeze();
    }

    public static function now(): int
    {
        return clock::now();
    }
}
