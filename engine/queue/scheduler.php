<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\console\application;
use MUCRM\engine\console\command_registry;
use MUCRM\engine\console\model_prune_command;
use MUCRM\engine\console\run_command_job;
use MUCRM\engine\support\cron;
use ReflectionClass;

/**
 * Agendador: enfileira os jobs e os comandos do app cuja schedule() corresponde ao
 * minuto atual.
 *
 * Executado por php mucrm cron:run, que deve rodar a cada minuto no cron do servidor:
 *
 *   * * * * * php /caminho/do/projeto/mucrm cron:run
 *
 * Procura jobs em app/shared/jobs, em app/modules/{modulo}/jobs e na pasta legada app/Jobs,
 * e comandos em app/console/commands e app/modules/{modulo}/commands. O comando vai para a
 * fila como run_command_job e roda no worker (jobs:work ou jobs:run).
 * A trava (scheduler_lock) impede que dois processos disparem a mesma tarefa no mesmo minuto.
 *
 * Retenção: com algum model usando a trait prunable (ou com prazo para as auditorias),
 * o model:prune vai para a fila no horário de system.prune.schedule (padrão '0 3 * * *';
 * null ou '' desliga).
 */
class scheduler
{
    private scheduler_lock $lock;

    public function __construct(?scheduler_lock $lock = null)
    {
        $this->lock = $lock ?? new scheduler_lock();
    }

    /**
     * Enfileira os jobs agendados para agora.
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

    /** Horário padrão do model:prune: todo dia às 03:00. */
    public const PRUNE_SCHEDULE = '0 3 * * *';

    /**
     * model:prune no horário, só quando há model para podar.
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
     * Comandos do app com schedule(): vão para a fila com os scheduled_arguments().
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
     * @return list<class-string<job>> Jobs concretos encontrados.
     */
    protected function discover_jobs(): array
    {
        $jobs  = [];
        $roots = [
            base_path('app/shared/jobs') => 'MUCRM\\shared\\jobs\\',
            base_path('app/Jobs')        => 'MUCRM\\Jobs\\',
        ];

        // Jobs dos módulos: app/modules/{modulo}/jobs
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
