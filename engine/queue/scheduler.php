<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\cron;
use ReflectionClass;

/**
 * Agendador: enfileira os jobs cuja schedule() corresponde ao minuto atual.
 *
 * Executado por php mucrm cron:run, que deve rodar a cada minuto no cron do servidor:
 *
 *   * * * * * php /caminho/do/projeto/mucrm cron:run
 *
 * Procura jobs em app/shared/jobs, em app/modules/{modulo}/jobs e na pasta legada app/Jobs.
 * A trava (scheduler_lock) impede que dois processos disparem a mesma tarefa no mesmo minuto.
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
