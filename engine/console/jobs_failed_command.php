<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\failed_jobs;

/**
 * Jobs that failed for good (they used up $tries):
 *
 *   php mucrm jobs:failed [--limit=50]     lists: id, date, queue, class and error
 *   php mucrm jobs:retry 12                puts 12 back on the queue (several are fine: 12 15 20)
 *   php mucrm jobs:retry all               puts every one back
 *   php mucrm jobs:forget 12               deletes 12
 *   php mucrm jobs:flush                   deletes every one
 *   php mucrm jobs:flush --older=7d        deletes those that failed more than 7 days ago (s, m, h, d)
 *
 * Uses failed_jobs, the same class an admin panel should call.
 */
final class jobs_failed_command
{
    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        $args = array_slice($argv, 2);

        return match ($argv[1] ?? '') {
            'jobs:retry'  => $this->retry($args, $out),
            'jobs:forget' => $this->forget($args, $out),
            'jobs:flush'  => $this->flush($args, $out),
            default       => $this->list($args, $out),
        };
    }

    /**
     * @param list<string> $args
     */
    private function list(array $args, output $out): int
    {
        $limit = (int) (self::option($args, 'limit') ?? 50);
        $jobs  = failed_jobs::all($limit);

        if ($jobs === []) {
            $out->line('No failed jobs.');

            return 0;
        }

        // Width of the id and queue columns so the table lines up.
        $idWidth    = max(2, ...array_map(static fn (array $job): int => strlen($job['id']), $jobs));
        $queueWidth = max(4, ...array_map(static fn (array $job): int => strlen($job['queue']), $jobs));

        $out->line(str_pad('ID', $idWidth) . '  ' . str_pad('FAILED AT', 19) . '  ' . str_pad('QUEUE', $queueWidth) . '  JOB');

        foreach ($jobs as $job) {
            $out->line(
                str_pad($job['id'], $idWidth) . '  '
                . str_pad($job['failed_at'], 19) . '  '
                . str_pad($job['queue'], $queueWidth) . '  '
                . $job['job']
            );
            $out->line(str_repeat(' ', $idWidth + 2) . $job['error']);
        }

        $total = failed_jobs::count();

        if ($total > count($jobs)) {
            $out->line();
            $out->line('Showing ' . count($jobs) . " of {$total} (use --limit=0 to see every one).");
        }

        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function retry(array $args, output $out): int
    {
        $ids = self::ids($args);

        if ($ids === []) {
            $out->error('Usage: php mucrm jobs:retry {id|all} [more ids]');

            return 1;
        }

        if ($ids === ['all']) {
            $out->line(failed_jobs::retry_all() . ' job(s) put back on the queue.');

            return 0;
        }

        $missing = 0;

        foreach ($ids as $id) {
            if (failed_jobs::retry($id)) {
                $out->line("Job {$id} put back on the queue.");
            } else {
                $out->error("Failed job {$id} not found.");
                $missing++;
            }
        }

        return $missing > 0 ? 1 : 0;
    }

    /**
     * @param list<string> $args
     */
    private function forget(array $args, output $out): int
    {
        $ids = self::ids($args);

        if ($ids === [] || in_array('all', $ids, true)) {
            $out->error('Usage: php mucrm jobs:forget {id} [more ids]   (to delete every one: jobs:flush)');

            return 1;
        }

        $missing = 0;

        foreach ($ids as $id) {
            if (failed_jobs::forget($id)) {
                $out->line("Failed job {$id} deleted.");
            } else {
                $out->error("Failed job {$id} not found.");
                $missing++;
            }
        }

        return $missing > 0 ? 1 : 0;
    }

    /**
     * @param list<string> $args
     */
    private function flush(array $args, output $out): int
    {
        $older = self::option($args, 'older');
        $count = failed_jobs::flush($older);

        $out->line(
            "{$count} failed job(s) deleted"
            . ($older !== null ? " (failed more than {$older} ago)." : '.')
        );

        return 0;
    }

    /**
     * Value of --name=value, or null.
     *
     * @param list<string> $args
     */
    private static function option(array $args, string $name): ?string
    {
        foreach ($args as $arg) {
            if (str_starts_with($arg, "--{$name}=")) {
                return substr($arg, strlen("--{$name}="));
            }
        }

        return null;
    }

    /**
     * Arguments that are not options (ids or 'all').
     *
     * @param list<string> $args
     * @return list<string>
     */
    private static function ids(array $args): array
    {
        return array_values(array_filter(
            $args,
            static fn (string $arg): bool => $arg !== '' && !str_starts_with($arg, '--')
        ));
    }
}
