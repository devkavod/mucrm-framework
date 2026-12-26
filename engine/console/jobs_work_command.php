<?php

namespace MUCRM\engine\console;

use InvalidArgumentException;
use MUCRM\engine\queue\worker;

/**
 * jobs:work — keeps running and runs each job as it arrives. In production, supervisor, systemd or
 * Kubernetes keeps it running (instead of jobs:run on cron).
 *
 *   php mucrm jobs:work
 *   php mucrm jobs:work --queue=high,default,low   runs all of high, then default, then low
 *   php mucrm jobs:work --sleep=3                  seconds to wait when the queue is empty
 *   php mucrm jobs:work --max-time=3600            exits after 1 hour (the supervisor starts another)
 *   php mucrm jobs:work --memory=128               exits when it uses more than 128 MB
 *   php mucrm jobs:work --max-jobs=1000            exits after 1000 jobs
 *   php mucrm jobs:work --stop-when-empty          exits when the queue empties
 *
 * When the system asks it to stop (SIGTERM: deploy, docker stop, kubectl), and PHP has the pcntl
 * extension, the current job finishes before the process exits. In maintenance (php mucrm down), it
 * waits without taking jobs.
 */
final class jobs_work_command
{
    /**
     * Options that take a number, and the name of each one in worker::work().
     */
    private const NUMERIC = [
        'sleep'    => 'sleep',
        'max-time' => 'max_time',
        'memory'   => 'memory',
        'max-jobs' => 'max_jobs',
    ];

    /**
     * Runs the command.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$queue, $options] = self::parse(array_slice($argv, 2));
        } catch (InvalidArgumentException $e) {
            $out->error('ERROR: ' . $e->getMessage());
            $out->error('Usage: php mucrm jobs:work [--queue=high,default] [--sleep=3] [--max-time=] [--memory=128] [--max-jobs=] [--stop-when-empty]');

            return 1;
        }

        $worker = new worker($queue);
        $queues = $worker->queues();

        $out->line(
            '[' . date('Y-m-d H:i:s') . '] jobs:work up'
            . ($queues !== null ? ' (queues ' . implode(' > ', $queues) . ')' : ' (every queue)')
            . (worker::supports_signals() ? '' : '; without pcntl, SIGTERM interrupts the current job')
        );

        $reason = $worker->work($options);

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:work exited: ' . self::reason_text($reason));

        return 0;
    }

    /**
     * Reads --queue= and the numeric options.
     *
     * @param list<string> $args
     * @return array{0: string|null, 1: array<string, int|bool>}
     *
     * @throws InvalidArgumentException Unknown option or a value that is not an integer.
     */
    public static function parse(array $args): array
    {
        $queue   = null;
        $options = [];

        foreach ($args as $arg) {
            if ($arg === '--stop-when-empty') {
                $options['stop_when_empty'] = true;

                continue;
            }

            if (!preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)) {
                throw new InvalidArgumentException("Unknown option: {$arg}");
            }

            [, $name, $value] = $m;

            if ($name === 'queue') {
                $queue = trim($value) !== '' ? $value : null;

                continue;
            }

            if (!isset(self::NUMERIC[$name])) {
                throw new InvalidArgumentException("Unknown option: --{$name}");
            }

            if (!ctype_digit($value)) {
                throw new InvalidArgumentException("--{$name} must be an integer (got: {$value}).");
            }

            $options[self::NUMERIC[$name]] = (int) $value;
        }

        return [$queue, $options];
    }

    private static function reason_text(string $reason): string
    {
        return match ($reason) {
            'stopped'  => 'stop requested (signal)',
            'max_time' => 'reached --max-time',
            'memory'   => 'reached --memory',
            'max_jobs' => 'reached --max-jobs',
            'empty'    => 'queue empty (--stop-when-empty)',
            'restart'  => 'restart requested (jobs:restart)',
            default    => $reason,
        };
    }
}
