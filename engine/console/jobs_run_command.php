<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\worker;

/**
 * jobs:run — runs the jobs waiting on the queue (up to the worker's limit) and exits.
 * If the command itself fails, it prints "ERROR jobs:run: …" and exits with code 1.
 *
 *   php mucrm jobs:run                 → every queue
 *   php mucrm jobs:run --queue=email   → only the email queue (the queue column)
 *   php mucrm jobs:run --queue=high,default → runs all of high before default
 *
 * For a process that keeps running and waits for new jobs, use jobs:work.
 */
final class jobs_run_command
{
    /**
     * Runs the command.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        $queue = null;

        foreach (array_slice($argv, 2) as $arg) {
            if (str_starts_with($arg, '--queue=')) {
                $queue = trim(substr($arg, strlen('--queue='))) ?: null;

                continue;
            }

            $out->error("Unknown option: {$arg}");
            $out->error('Usage: php mucrm jobs:run [--queue=high,default]');

            return 1;
        }

        // In maintenance (php mucrm down), the jobs wait on the queue: a deploy may be changing the
        // code or the database.
        if (\MUCRM\engine\foundation\maintenance::active()) {
            $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run: application is in maintenance, jobs stay on the queue (php mucrm up to come back)');

            return 0;
        }

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run start' . ($queue !== null ? " (queue {$queue})" : ''));

        (new worker($queue))->run();

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run ok');

        return 0;
    }
}
