<?php

namespace MUCRM\engine\support;

use DateTimeInterface;

/**
 * The clock the framework uses. In production it is PHP's time(). In tests, clock_fake can
 * stop it or move it, which changes the time seen by cron, the scheduler lock, and array_cache.
 */
final class clock
{
    private static ?int $frozen = null;

    /** Returns the current time in seconds (unix timestamp), or the frozen time. */
    public static function now(): int
    {
        return self::$frozen ?? time();
    }

    /**
     * Stops the clock at the given moment.
     *
     * @param int|DateTimeInterface|string $at Unix timestamp, date object, or text such as '2026-03-04 10:00'.
     * @throws \InvalidArgumentException When the text is not a date.
     */
    public static function freeze(int|DateTimeInterface|string $at): void
    {
        if ($at instanceof DateTimeInterface) {
            self::$frozen = $at->getTimestamp();

            return;
        }

        if (is_string($at)) {
            $ts = strtotime($at);

            if ($ts === false) {
                throw new \InvalidArgumentException("Instante inválido: {$at}");
            }

            self::$frozen = $ts;

            return;
        }

        self::$frozen = $at;
    }

    /**
     * Moves the clock forward by this many seconds and keeps it stopped there.
     */
    public static function travel(int $seconds): void
    {
        self::$frozen = self::now() + $seconds;
    }

    /** Goes back to the real time. */
    public static function unfreeze(): void
    {
        self::$frozen = null;
    }

    /** Tells whether the clock is stopped. */
    public static function frozen(): bool
    {
        return self::$frozen !== null;
    }

    /**
     * Works like PHP's date(), with this clock's time.
     */
    public static function format(string $format): string
    {
        return date($format, self::now());
    }
}
