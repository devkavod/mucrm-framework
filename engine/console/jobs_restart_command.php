<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\worker;

/**
 * jobs:restart — asks each running jobs:work to stop after the current job. The
 * program that keeps it running (supervisor, systemd) starts another one, with the new code
 * and config.
 *
 *   php mucrm jobs:restart
 *
 * websocket:serve also restarts, and the browsers connect again by themselves.
 *
 * Run it after a deploy or after changing .env. The request is written in
 * storage/framework/queue-restart: with several servers, run it on each one.
 */
final class jobs_restart_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Usage: php mucrm jobs:restart');

            return 1;
        }

        worker::request_restart();

        $out->line('Restart requested: each jobs:work exits after the current job and the supervisor starts another.');

        return 0;
    }
}
