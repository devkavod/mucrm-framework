<?php

namespace MUCRM\engine\support;

/**
 * Avalia expressões cron de 5 campos (minuto, hora, dia, mês, dia da semana) no
 * horário atual. Usado pelo scheduler.
 *
 * Cada campo aceita '*' (qualquer valor), um número fixo ou um intervalo no formato
 * asterisco-barra-número (ex.: o atalho '@everyFiveMinutes'). Listas (1,15) e faixas
 * (1-5) não são suportadas.
 *
 * Atalhos: '@everyMinute', '@everyFiveMinutes', '@everyTenMinutes', '@hourly',
 * '@daily', '@weekly', '@monthly' e '@yearly'.
 */
class cron
{
    /**
     * Indica se a expressão corresponde ao minuto atual.
     */
    public static function matches(
        string $expression
    ): bool {

        $expression = trim($expression);

        // Atalhos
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

        // Qualquer valor
        if ($expression === '*') {
            return true;
        }

        // Intervalo (ex.: a cada 5, 10 ou 30)
        if (str_starts_with($expression, '*/')) {

            $interval = (int) str_replace(
                '*/',
                '',
                $expression
            );

            return $value % $interval === 0;
        }

        // Valor fixo
        return (int) $expression === (int) $value;
    }
}
