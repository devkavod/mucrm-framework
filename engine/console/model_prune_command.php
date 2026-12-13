<?php

namespace MUCRM\engine\console;

use MUCRM\engine\audit\audit;
use MUCRM\engine\eloquent\concerns\prunable;
use MUCRM\engine\eloquent\model_finder;

/**
 * model:prune — apaga o que passou do prazo de guarda (trait prunable).
 *
 *   php mucrm model:prune                       todos os models com prunable
 *   php mucrm model:prune --model=access_log    só este (nome da classe ou o completo)
 *   php mucrm model:prune --pretend             só conta, não apaga
 *   php mucrm model:prune --chunk=500           registros por lote (padrão 1000)
 *
 * As auditorias entram quando config system.audit.retention_days tem um prazo.
 * O cron:run põe este comando na fila sozinho (system.prune.schedule, padrão 03:00)
 * quando há algo para podar.
 */
final class model_prune_command
{
    private const USAGE = 'Uso: php mucrm model:prune [--model=classe] [--pretend] [--chunk=1000]';

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $only    = [];
        $pretend = false;
        $chunk   = 1000;

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '--pretend') {
                $pretend = true;
                continue;
            }

            if (preg_match('/^--model=(.+)$/', $arg, $m)) {
                $only = array_merge($only, array_filter(array_map('trim', explode(',', $m[1]))));
                continue;
            }

            if (preg_match('/^--chunk=(\d+)$/', $arg, $m) && (int) $m[1] > 0) {
                $chunk = (int) $m[1];
                continue;
            }

            $out->error("ERRO: opção desconhecida: {$arg}");
            $out->error(self::USAGE);

            return 1;
        }

        $models = self::models();

        if ($only !== []) {
            $selected = [];

            foreach ($only as $name) {
                $class = self::match($name, $models);

                if ($class === null) {
                    $out->error("ERRO: model sem prunable: {$name}");

                    return 1;
                }

                $selected[] = $class;
            }

            $models = array_values(array_unique($selected));
        }

        if ($models === []) {
            $out->line('Nenhum model com prunable.');

            return 0;
        }

        $total = 0;

        foreach ($models as $class) {
            $count  = $pretend ? $class::prunable_count() : $class::prune_all($chunk);
            $total += $count;

            $out->line('  ' . str_pad(self::short($class), 30) . ' ' . $count . ($pretend ? ' para apagar' : ' apagados'));
        }

        $out->line();
        $out->line($pretend ? "Total: {$total} para apagar (nada foi apagado)." : "Total: {$total} apagados.");

        return 0;
    }

    /**
     * Models com prunable no app e, com prazo configurado, as auditorias.
     *
     * @return list<class-string>
     */
    public static function models(): array
    {
        $models = model_finder::using(prunable::class);

        if (audit::retention_days() !== null) {
            $models[] = audit::class;
        }

        return $models;
    }

    /** @param list<class-string> $models */
    private static function match(string $name, array $models): ?string
    {
        $name = ltrim($name, '\\');

        foreach ($models as $class) {
            if ($class === $name || self::short($class) === $name) {
                return $class;
            }
        }

        return null;
    }

    private static function short(string $class): string
    {
        $parts = explode('\\', $class);

        return (string) end($parts);
    }
}
