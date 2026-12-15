<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\job;
use MUCRM\engine\support\log;

/**
 * Runs a scheduled app command through the queue (command::schedule()). cron:run only
 * queues it: the command runs on the worker, with its output logged and a failure recorded
 * like any other job (php mucrm jobs:failed).
 *
 * App commands only: a payload never runs migrate:fresh or another framework command.
 *
 * Payload: ['command' => 'billing:close-month', 'arguments' => ['--month=previous']].
 */
final class run_command_job extends job
{
    /** A command (close the month, import) cannot always run twice: one attempt. */
    public int $tries = 1;

    /** Output lines kept in the log. */
    private const LOG_LINES = 50;

    public function handle(): void
    {
        $name      = (string) ($this->data['command'] ?? '');
        $arguments = array_values(array_map('strval', (array) ($this->data['arguments'] ?? [])));

        $application = new application();

        if (!$application->is_schedulable($name)) {
            throw new \RuntimeException("App command not found: [{$name}].");
        }

        $out   = output::buffer();
        $start = microtime(true);
        $code  = $application->run(['mucrm', $name, ...$arguments], $out);

        $lines = array_map(
            static fn (array $line): string => ($line['stream'] === output::ERR ? '! ' : '') . $line['text'],
            $out->lines()
        );

        $context = [
            'command' => $name,
            'code'    => $code,
            'seconds' => round(microtime(true) - $start, 2),
            'output'  => array_slice($lines, -self::LOG_LINES),
        ];

        if ($code !== 0) {
            log::error("Scheduled command {$name} exited with code {$code}.", $context);

            $errors = array_values(array_filter($out->lines(), static fn (array $line): bool => $line['stream'] === output::ERR && $line['text'] !== ''));
            $last   = $errors === [] ? '' : ': ' . end($errors)['text'];

            throw new \RuntimeException("{$name} exited with code {$code}{$last}");
        }

        log::info("Scheduled command {$name} finished.", $context);
    }
}
