<?php

namespace MUCRM\engine\support;

use DateTimeInterface;

/**
 * Relógio do motor. Em produção é o time() do PHP. Nos testes, clock_fake
 * congela ou avança o instante usado por cron, trava do scheduler e array_cache.
 */
final class clock
{
    private static ?int $frozen = null;

    public static function now(): int
    {
        return self::$frozen ?? time();
    }

    /**
     * Congela o relógio no instante informado (unix ou DateTimeInterface).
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
     * Avança o relógio congelado (ou congela em now+$seconds se ainda livre).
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
     * date() em cima do instante atual do clock.
     */
    public static function format(string $format): string
    {
        return date($format, self::now());
    }
}
