<?php

namespace MUCRM\engine\console;

/**
 * make:job — cria um job em app/shared/jobs (ou no módulo, com --module=).
 *
 *   php mucrm make:job send_report                → app/shared/jobs/send_report_job.php
 *   php mucrm make:job send_report --module=blog  → app/modules/blog/jobs/send_report_job.php
 *
 * O nome é convertido para snake_case e recebe o sufixo _job. O stub já traz
 * schedule() (cron opcional) e handle().
 */
final class make_job_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            $class = scaffolding::ensure_suffix(scaffolding::snake($positionals[0]), 'job');
            scaffolding::assert_identifier($class, 'Nome do job');

            $target   = generator::place('jobs', $class, generator::module($flags['module'] ?? null));
            $absolute = $target['path'];

            scaffolding::write_file($absolute, $this->stub($target['namespace'], $class));
            $out->line('Job criado: ' . scaffolding::relative($absolute));

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function stub(string $namespace, string $class): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\queue\\job;

class {$class} extends job
{
    /**
     * Cron opcional (ex.: '10 3 * * *' ou '@daily').
     * null = só roda quando despachado manualmente.
     */
    public function schedule(): ?string
    {
        return null;
    }

    public function handle(): void
    {
        //
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error("Uso:");
        $out->error("  php mucrm make:job send_report");
        $out->error("  php mucrm make:job FinanceRecurrenceJob");
        $out->error("  php mucrm make:job send_report --module=blog");
    }
}
