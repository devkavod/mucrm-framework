<?php

namespace MUCRM\engine\support;

use DateTimeInterface;

/**
 * Engine clock. In production this is PHP's time(). In tests, clock_fake
 * freezes or moves the instant used by cron, the scheduler lock, and array_cache.
 */
final class clock
{
    private static ?int $frozen = null;

    public static function now(): int
    {
        return self::$frozen ?? time();
    }

    /**
     * Freezes the clock at the given instant (unix timestamp or DateTimeInterface).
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
     * Moves the frozen clock forward (or freezes it at now+$seconds if it is still free).
     */
    public static function travel(int $seconds): void
    {
        self::$frozen = self::now() + $seconds;
    }

    public static function unfreeze(): void
    {
        self::$frozen = null;
    }

    public static function frozen(): bool
    {
        return self::$frozen !== null;
    }

    /**
     * date() against the clock's current instant.
     */
    public static function format(string $format): string
    {
        return date($format, self::now());
    }
}
