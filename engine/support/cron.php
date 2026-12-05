<?php

namespace MUCRM\engine\support;

class cron
{
    public static function matches(
        string $expression
    ): bool {

        $expression = trim($expression);

        /**
         * Aliases
         */
        $aliases = [

            '@everyMinute' => '* * * * *',

            '@everyFiveMinutes' => '*/5 * * * *',

            '@everyTenMinutes' => '*/10 * * * *',

            '@hourly' => '0 * * * *',

            '@daily' => '0 0 * * *',

            '@weekly' => '0 0 * * 0',

            '@monthly' => '0 0 1 * *',

            '@yearly' => '0 0 1 1 *',
        ];

        if (isset($aliases[$expression])) {
            $expression = $aliases[$expression];
        }

        $parts = explode(' ', $expression);

        if (count($parts) !== 5) {
            return false;
        }

        [
            $minute,
            $hour,
            $day,
            $month,
            $weekDay
        ] = $parts;

        return
            static::match_part($minute, date('i')) &&
            static::match_part($hour, date('G')) &&
            static::match_part($day, date('j')) &&
            static::match_part($month, date('n')) &&
            static::match_part($weekDay, date('w'));
    }

    protected static function match_part(
        string $expression,
        string|int $value
    ): bool {

        /**
         * *
         */
        if ($expression === '*') {
            return true;
        }

        /**
         * /5
         * /10
         * /30
         */
        if (str_starts_with($expression, '*/')) {

            $interval = (int) str_replace(
                '*/',
                '',
                $expression
            );

            return $value % $interval === 0;
        }

        /**
         * Valor fixo
         */
        return (int) $expression === (int) $value;
    }
}
