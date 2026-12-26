<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\scheduler;
use MUCRM\engine\support\clock;

/**
 * cron:run — puts on the queue the jobs scheduled for the current minute. The server cron
 * must call it every minute.
 * If something fails, it prints "ERROR cron:run: …" and exits with code 1.
 */
final class cron_run_command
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
        $extra = array_slice($argv, 2);

        if ($extra !== []) {
            $out->error('Unknown option: ' . $extra[0]);
            $out->error('Usage: php mucrm cron:run');

            return 1;
        }

        $now = clock::format('Y-m-d H:i:s');

        if (\MUCRM\engine\foundation\maintenance::active()) {
            $out->line('[' . $now . '] cron:run: application is in maintenance, nothing was scheduled (php mucrm up to come back)');

            return 0;
        }

        $out->line('[' . $now . '] cron:run start');

        (new scheduler())->run();

        $out->line('[' . clock::format('Y-m-d H:i:s') . '] cron:run ok');

        return 0;
    }
}
