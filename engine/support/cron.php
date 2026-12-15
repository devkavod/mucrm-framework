<?php

namespace MUCRM\engine\support;

/**
 * Evaluates 5-field cron expressions (minute, hour, day, month, weekday) against
 * the current time. Used by the scheduler.
 *
 * Each field accepts '*' (any value), a fixed number, or a step in the form
 * asterisk-slash-number (for example the '@everyFiveMinutes' alias). Lists (1,15)
 * and ranges (1-5) are not supported.
 *
 * Aliases: '@everyMinute', '@everyFiveMinutes', '@everyTenMinutes', '@hourly',
 * '@daily', '@weekly', '@monthly' e '@yearly'.
 */
class cron
{
    /**
     * Whether the expression matches the current minute.
     */
    public static function matches(
        string $expression
    ): bool {

        $expression = trim($expression);

        // Aliases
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
            static::match_part($minute, clock::format('i')) &&
            static::match_part($hour, clock::format('G')) &&
            static::match_part($day, clock::format('j')) &&
            static::match_part($month, clock::format('n')) &&
            static::match_part($weekDay, clock::format('w'));
    }

    protected static function match_part(
        string $expression,
        string|int $value
    ): bool {

        // Any value
        if ($expression === '*') {
            return true;
        }

        // Step (for example every 5, 10, or 30)
        if (str_starts_with($expression, '*/')) {

            $interval = (int) str_replace(
                '*/',
                '',
                $expression
            );

            return $value % $interval === 0;
        }

        // Fixed value
        return (int) $expression === (int) $value;
    }
}
