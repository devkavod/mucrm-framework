<?php

namespace MUCRM\engine\support;

/**
 * Tells whether a cron expression matches the current time. An expression has 5 fields
 * (minute, hour, day, month, weekday). Used by the scheduler.
 *
 * Each field accepts:
 *   *        any value
 *   15       a fixed number
 *   1,15     a list
 *   1-5      a range
 *   9-18/3   every 3 inside the range (9, 12, 15, 18)
 *   the step: asterisk-slash-number, for values divisible by the number (see the
 *            '@everyFiveMinutes' alias)
 *
 * Weekday: 0 to 6, 0 is Sunday (7 is also Sunday). With both the day and the weekday filled
 * in, both must match: '0 9 1 * 1' runs on the 1st only when it is a Monday. (The cron of
 * Linux runs when either matches.)
 *
 * The time is the one of the app's timezone. Where the clock goes back an hour, an
 * expression inside that hour matches twice; where it goes forward, it does not match that day.
 *
 * Aliases: '@everyMinute', '@everyFiveMinutes', '@everyTenMinutes', '@hourly',
 * '@daily', '@weekly', '@monthly' and '@yearly'.
 */
class cron
{
    private const ALIASES = [
        '@everyMinute'      => '* * * * *',
        '@everyFiveMinutes' => '*/5 * * * *',
        '@everyTenMinutes'  => '*/10 * * * *',
        '@hourly'           => '0 * * * *',
        '@daily'            => '0 0 * * *',
        '@weekly'           => '0 0 * * 0',
        '@monthly'          => '0 0 1 * *',
        '@yearly'           => '0 0 1 1 *',
    ];

    /** Field → [smallest value, largest value, date() letter that reads it now]. */
    private const FIELDS = [
        'minuto'        => [0, 59, 'i'],
        'hora'          => [0, 23, 'G'],
        'dia'           => [1, 31, 'j'],
        'mês'           => [1, 12, 'n'],
        'dia da semana' => [0, 7, 'w'],
    ];

    /**
     * Whether the expression matches the current minute.
     *
     * @throws \InvalidArgumentException When the expression is not valid.
     */
    public static function matches(
        string $expression
    ): bool {
        $expression = trim($expression);
        $fields     = preg_split('/\s+/', self::ALIASES[$expression] ?? $expression) ?: [];

        if (count($fields) !== count(self::FIELDS)) {
            throw new \InvalidArgumentException(
                "Expressão cron inválida: [{$expression}]. Use 5 campos (minuto hora dia mês dia-da-semana) ou um destes nomes: "
                . implode(', ', array_keys(self::ALIASES)) . '.'
            );
        }

        $matches = true;

        // Every field is checked, even after one that does not match. This way a mistake in the last
        // field shows up right away, not only on the day the others match.
        foreach (array_keys(self::FIELDS) as $index => $name) {
            [$min, $max, $format] = self::FIELDS[$name];

            $values = self::values($fields[$index], $min, $max);

            if ($values === null) {
                throw new \InvalidArgumentException("Expressão cron inválida: [{$expression}]. O campo {$name} não aceita \"{$fields[$index]}\" (vai de {$min} a {$max}).");
            }

            $current = (int) clock::format($format);

            if ($name === 'dia da semana' && $current === 0 && in_array(7, $values, true)) {
                $current = 7;
            }

            $matches = $matches && in_array($current, $values, true);
        }

        return $matches;
    }

    /**
     * Lists every value a field accepts; null when the text is not valid.
     *
     * @return list<int>|null
     */
    private static function values(string $field, int $min, int $max): ?array
    {
        $values = [];

        foreach (explode(',', $field) as $part) {
            if (!preg_match('~^(?:(\*)|(\d{1,2})(?:-(\d{1,2}))?)(?:/(\d{1,2}))?$~', $part, $m, PREG_UNMATCHED_AS_NULL)) {
                return null;
            }

            $any  = ($m[1] ?? null) !== null;
            $from = $any ? $min : (int) $m[2];
            $to   = $any ? $max : (int) ($m[3] ?? $m[2]);
            $step = $m[4] ?? null;

            // '5/10' (a step with no range) is refused: programs disagree on what it means.
            if ($from < $min || $to > $max || $from > $to || ($step !== null && ((int) $step === 0 || (!$any && $m[3] === null)))) {
                return null;
            }

            foreach (range($from, $to, 1) as $value) {
                // With '*' the step counts from zero: day */2 is 2, 4, 6...
                if ($step === null || ($value - ($any ? 0 : $from)) % (int) $step === 0) {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }
}
