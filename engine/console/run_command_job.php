<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\job;
use MUCRM\engine\support\log;

/**
 * Runs a scheduled command (command::schedule()) on the queue. cron:run only puts it there;
 * the queue worker runs it. The output goes to the log, and a failure is recorded like in any
 * other job (php mucrm jobs:failed).
 *
 * Only app commands and model:prune are accepted: a job can never run migrate:fresh or another
 * framework command.
 *
 * There is no time limit, unlike other jobs: closing a month can take an hour. To set a limit for
 * one command, use command::scheduled_timeout().
 *
 * Job data: ['command' => 'billing:close-month', 'arguments' => ['--month=previous']],
 * and 'timeout' when there is a limit.
 */
final class run_command_job extends job
{
    /** Only one attempt: running a command again (close the month, import) could repeat its work. */
    public int $tries = 1;

    /** Time limit in seconds. 0 = no limit, unless the job data has 'timeout'. */
    public int $timeout = 0;

    /** How many of the last output lines go to the log. */
    private const LOG_LINES = 50;

    /**
     * @param array<string, mixed> $data 'command', 'arguments' and, optionally, 'timeout'.
     */
    public function __construct(array $data = [])
    {
        parent::__construct($data);

        $this->timeout = max(0, (int) ($data['timeout'] ?? 0));
    }

    /**
     * Runs the command and writes the result to the log.
     *
     * @throws \RuntimeException When the command does not exist or exits with an error.
     */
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
