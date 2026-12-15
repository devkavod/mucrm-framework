<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\console\application;
use MUCRM\engine\console\command_registry;
use MUCRM\engine\console\model_prune_command;
use MUCRM\engine\console\run_command_job;
use MUCRM\engine\support\cron;
use ReflectionClass;

/**
 * Scheduler: queues the jobs and app commands whose schedule() matches the
 * current minute.
 *
 * Run by php mucrm cron:run, which should run every minute on the server cron:
 *
 *   * * * * * php /caminho/do/projeto/mucrm cron:run
 *
 * It looks for jobs in app/shared/jobs, app/modules/{modulo}/jobs and the legacy app/Jobs
 * folder, and commands in app/console/commands and app/modules/{modulo}/commands. The
 * command goes on the queue as run_command_job and runs on the worker (jobs:work or jobs:run).
 * The lock (scheduler_lock) stops two processes from firing the same task in the same minute.
 *
 * Retention: if any model uses the prunable trait (or audits have a retention),
 * model:prune goes on the queue at system.prune.schedule (default '0 3 * * *';
 * null or '' turns it off).
 */
class scheduler
{
    private scheduler_lock $lock;

    public function __construct(?scheduler_lock $lock = null)
    {
        $this->lock = $lock ?? new scheduler_lock();
    }

    /**
     * Queues the jobs scheduled for now.
     */
    public function run(): void
    {
        foreach ($this->discover_jobs() as $jobClass) {
            $job = new $jobClass();

            $expression = $job->schedule();

            if (!$expression) {
                continue;
            }

            if (!cron::matches($expression)) {
                continue;
            }

            if (!$this->lock->acquire($jobClass)) {
                continue;
            }

            queue::push($job);
        }

        $this->run_commands();
        $this->run_prune();
    }

    /** Default model:prune time: every day at 03:00. */
    public const PRUNE_SCHEDULE = '0 3 * * *';

    /**
     * model:prune at its time, only when there is a model to prune.
     */
    private function run_prune(): void
    {
        $prune = function_exists('config') ? config('system.prune') : null;

        $expression = is_array($prune) && array_key_exists('schedule', $prune)
            ? $prune['schedule']
            : self::PRUNE_SCHEDULE;

        if (!is_string($expression) || $expression === '' || !cron::matches($expression)) {
            return;
        }

        if (model_prune_command::models() === []) {
            return;
        }

        if (!$this->lock->acquire('command:model:prune')) {
            return;
        }

        queue::push(new run_command_job(['command' => 'model:prune', 'arguments' => []]));
    }

    /**
     * App commands with schedule(): they go on the queue with scheduled_arguments().
     */
    private function run_commands(): void
    {
        $commands = command_registry::discover(application::engine_commands())['commands'];

        foreach ($commands as $name => $class) {
            $command    = new $class();
            $expression = $command->schedule();

            if (!$expression || !cron::matches($expression)) {
                continue;
            }

            if (!$this->lock->acquire('command:' . $name)) {
                continue;
            }

            queue::push(new run_command_job([
                'command'   => $name,
                'arguments' => array_values(array_map('strval', $command->scheduled_arguments())),
            ]));
        }
    }

    /**
     * @return list<class-string<job>> Concrete jobs that were found.
     */
    protected function discover_jobs(): array
    {
        $jobs  = [];
        $roots = [
            base_path('app/shared/jobs') => 'MUCRM\\shared\\jobs\\',
            base_path('app/Jobs')        => 'MUCRM\\Jobs\\',
        ];

        // Module jobs: app/modules/{modulo}/jobs
        foreach (glob(base_path('app/modules') . '/*/jobs', GLOB_ONLYDIR) ?: [] as $dir) {
            $roots[$dir] = 'MUCRM\\modules\\' . basename(dirname($dir)) . '\\jobs\\';
        }

        foreach ($roots as $dir => $namespace) {
            if (!is_dir($dir)) {
                continue;
            }

            foreach (glob($dir . '/*.php') as $file) {
                $class = $namespace . basename($file, '.php');

                if (!class_exists($class)) {
                    continue;
                }

                $reflection = new ReflectionClass($class);

                if ($reflection->isAbstract()) {
                    continue;
                }

                if (!$reflection->isSubclassOf(job::class)) {
                    continue;
                }

                $jobs[] = $class;
            }
        }

        return $jobs;
    }
}
