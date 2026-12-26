<?php

namespace MUCRM\engine\console;

use MUCRM\engine\foundation\maintenance;

/**
 * down and up — turn maintenance mode on and off.
 *
 *   php mucrm down                      visitors see the maintenance page (errors.503, HTTP 503)
 *   php mucrm down --secret             creates a secret: who opens /{secret} can use the site
 *   php mucrm down --secret=deploy-42   uses this secret
 *   php mucrm down --retry=60           tells browsers and robots to come back in 60 seconds
 *   php mucrm up                        brings the site back
 *
 * Running down again replaces the options. In maintenance, cron:run and jobs:run do
 * nothing; migration commands and the rest keep working.
 */
final class maintenance_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        return application::command_name($argv) === 'up'
            ? $this->up(array_slice($argv, 2), $out)
            : $this->down(array_slice($argv, 2), $out);
    }

    /**
     * Turns maintenance mode on.
     *
     * @param list<string> $args
     */
    private function down(array $args, output $out): int
    {
        $secret = null;
        $retry  = null;

        foreach ($args as $arg) {
            if ($arg === '--secret') {
                $secret = maintenance::generate_secret();
            } elseif (str_starts_with($arg, '--secret=')) {
                $secret = substr($arg, 9);
            } elseif (str_starts_with($arg, '--retry=') && ctype_digit(substr($arg, 8)) && (int) substr($arg, 8) > 0) {
                $retry = (int) substr($arg, 8);
            } else {
                $out->error('ERROR: invalid option: ' . $arg);
                $out->error('Usage: php mucrm down [--secret | --secret=value] [--retry=seconds]');

                return 1;
            }
        }

        $wasDown = maintenance::active();

        try {
            maintenance::enable($secret, $retry);
        } catch (\Throwable $e) {
            $out->error('ERROR: ' . $e->getMessage());

            return 1;
        }

        $out->line($wasDown
            ? 'The application was already in maintenance; the options were updated.'
            : 'Application in maintenance mode: the site answers 503 and jobs do not run.');

        if ($secret !== null) {
            $out->line("Access granted at: /{$secret} (it applies to the browser that opens that address)");
        }

        $out->line('To bring it back: php mucrm up');

        return 0;
    }

    /**
     * Turns maintenance mode off.
     *
     * @param list<string> $args
     */
    private function up(array $args, output $out): int
    {
        if ($args !== []) {
            $out->error('ERROR: invalid option: ' . implode(' ', $args));
            $out->error('Usage: php mucrm up');

            return 1;
        }

        try {
            $wasDown = maintenance::disable();
        } catch (\Throwable $e) {
            $out->error('ERROR: ' . $e->getMessage());

            return 1;
        }

        $out->line($wasDown ? 'The application is back up.' : 'The application was not in maintenance.');

        return 0;
    }
}
