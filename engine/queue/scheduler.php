<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\console\application;
use MUCRM\engine\console\command_registry;
use MUCRM\engine\console\model_prune_command;
use MUCRM\engine\console\run_command_job;
use MUCRM\engine\support\cron;
use MUCRM\engine\support\log;
use ReflectionClass;
use Throwable;

/**
 * Scheduler: queues the jobs and app commands whose schedule() matches the
 * current minute.
 *
 * Run by php mucrm cron:run, which should run every minute on the server cron:
 *
 *   * * * * * php /caminho/do/projeto/mucrm cron:run
 *
 * It looks for jobs in app/shared/jobs, app/modules/{modulo}/jobs and app/Jobs, and for
 * commands in app/console/commands and app/modules/{modulo}/commands. A
 * command goes on the queue as run_command_job and runs on the worker (jobs:work or jobs:run).
 * The lock (scheduler_lock) stops two processes from queueing the same task in the same minute.
 * With several servers, it needs a cache they all share (system.cache.default = redis).
 *
 * A task with a problem (invalid schedule(), queue down) goes to the log and the others are
 * queued as usual. A task still running when its time comes again is queued again.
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
            $this->guard($jobClass, function () use ($jobClass): void {
                $job = new $jobClass();

                $this->queue_when_due($jobClass, $job->schedule(), static fn (): job => $job);
            });
        }

        $this->guard('commands', fn () => $this->run_commands());
        $this->guard('model:prune', fn () => $this->run_prune());
    }

    /** Runs one task; its error goes to the log and does not stop the others. */
    private function guard(string $task, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            log::error("A tarefa agendada {$task} não entrou na fila: " . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }

    /**
     * Puts the task on the queue if it is due and nobody has done it in this minute.
     *
     * @param callable(): job $job
     */
    private function queue_when_due(string $task, ?string $expression, callable $job): void
    {
        if (!$expression || !cron::matches($expression) || !$this->lock->acquire($task)) {
            return;
        }

        try {
            queue::push($job());
        } catch (Throwable $e) {
            // The task was not queued: another cron:run in this minute may try.
            $this->lock->release($task);

            throw $e;
        }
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

        // The time is checked first because models() opens every model file, which is slower.
        if (!is_string($expression) || $expression === '' || !cron::matches($expression) || model_prune_command::models() === []) {
            return;
        }

        $this->queue_when_due('command:model:prune', $expression, static fn (): job => new run_command_job([
            'command'   => 'model:prune',
            'arguments' => [],
        ]));
    }

    /**
     * Queues the app commands that have a schedule(), with the arguments from scheduled_arguments().
     */
    private function run_commands(): void
    {
        $commands = command_registry::discover(application::engine_commands())['commands'];

        foreach ($commands as $name => $class) {
            $this->guard($name, function () use ($name, $class): void {
                $command = new $class();

                $this->queue_when_due('command:' . $name, $command->schedule(), static function () use ($name, $command): job {
                    $data = [
                        'command'   => $name,
                        'arguments' => array_values(array_map('strval', $command->scheduled_arguments())),
                    ];

                    if ($command->scheduled_timeout() > 0) {
                        $data['timeout'] = $command->scheduled_timeout();
                    }

                    return new run_command_job($data);
                });
            });
        }
    }

    /**
     * Finds the job classes of the app (abstract classes are left out).
     *
     * @return list<class-string<job>>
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
