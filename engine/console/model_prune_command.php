<?php

namespace MUCRM\engine\console;

use MUCRM\engine\audit\audit;
use MUCRM\engine\eloquent\concerns\prunable;
use MUCRM\engine\eloquent\model_finder;

/**
 * model:prune — deletes old records: the models with the prunable trait say how long each one is
 * kept.
 *
 *   php mucrm model:prune                       every model with prunable
 *   php mucrm model:prune --model=access_log    only this one (class name or the full name)
 *   php mucrm model:prune --pretend             only counts, does not delete
 *   php mucrm model:prune --chunk=500           records per batch (default 1000)
 *
 * The audits table (history of changes) is included when system.audit.retention_days is set.
 * cron:run queues this command on its own (system.prune.schedule, default 03:00)
 * when there is a model to clean.
 */
final class model_prune_command
{
    private const USAGE = 'Usage: php mucrm model:prune [--model=class] [--pretend] [--chunk=1000]';

    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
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

            $out->error("ERROR: unknown option: {$arg}");
            $out->error(self::USAGE);

            return 1;
        }

        $models = self::models();

        if ($only !== []) {
            $selected = [];

            foreach ($only as $name) {
                $class = self::match($name, $models);

                if ($class === null) {
                    $out->error("ERROR: model without prunable: {$name}");

                    return 1;
                }

                $selected[] = $class;
            }

            $models = array_values(array_unique($selected));
        }

        if ($models === []) {
            $out->line('No model with prunable.');

            return 0;
        }

        $total = 0;

        foreach ($models as $class) {
            $count  = $pretend ? $class::prunable_count() : $class::prune_all($chunk);
            $total += $count;

            $out->line('  ' . str_pad(self::short($class), 30) . ' ' . $count . ($pretend ? ' to delete' : ' deleted'));
        }

        $out->line();
        $out->line($pretend ? "Total: {$total} to delete (nothing was deleted)." : "Total: {$total} deleted.");

        return 0;
    }

    /**
     * Lists the app models with prunable and, when it has a number of days configured, the audits.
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

    /**
     * Finds the model by the short or the full class name.
     *
     * @param list<class-string> $models
     */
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
