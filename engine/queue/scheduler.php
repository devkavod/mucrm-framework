<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\cron;
use ReflectionClass;

class scheduler
{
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

            queue::push($job);
        }
    }

    protected function discover_jobs(): array
    {
        $jobs  = [];
        $roots = [
            base_path('app/shared/jobs') => 'MUCRM\\shared\\jobs\\',
            base_path('app/Jobs')        => 'MUCRM\\Jobs\\',
        ];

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
