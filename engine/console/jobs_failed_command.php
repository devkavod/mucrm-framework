<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\failed_jobs;

/**
 * Jobs que falharam de vez (esgotaram $tries):
 *
 *   php mucrm jobs:failed [--limit=50]     lista: id, data, fila, classe e erro
 *   php mucrm jobs:retry 12                devolve o 12 para a fila (aceita vários: 12 15 20)
 *   php mucrm jobs:retry all               devolve todos
 *   php mucrm jobs:forget 12               apaga o 12
 *   php mucrm jobs:flush                   apaga todos
 *   php mucrm jobs:flush --older=7d        apaga os que falharam há mais de 7 dias (s, m, h, d)
 *
 * Usa failed_jobs, a mesma classe que um painel administrativo deve chamar.
 */
final class jobs_failed_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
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
            $out->line('Nenhum job falho.');

            return 0;
        }

        // Largura das colunas de id e fila para alinhar a tabela.
        $idWidth    = max(2, ...array_map(static fn (array $job): int => strlen($job['id']), $jobs));
        $queueWidth = max(4, ...array_map(static fn (array $job): int => strlen($job['queue']), $jobs));

        $out->line(str_pad('ID', $idWidth) . '  ' . str_pad('FALHOU EM', 19) . '  ' . str_pad('FILA', $queueWidth) . '  JOB');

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
            $out->line('Mostrando ' . count($jobs) . " de {$total} (use --limit=0 para ver todos).");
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
            $out->error('Uso: php mucrm jobs:retry {id|all} [outros ids]');

            return 1;
        }

        if ($ids === ['all']) {
            $out->line(failed_jobs::retry_all() . ' job(s) devolvido(s) à fila.');

            return 0;
        }

        $missing = 0;

        foreach ($ids as $id) {
            if (failed_jobs::retry($id)) {
                $out->line("Job {$id} devolvido à fila.");
            } else {
                $out->error("Job falho {$id} não encontrado.");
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
            $out->error('Uso: php mucrm jobs:forget {id} [outros ids]   (para apagar todos: jobs:flush)');

            return 1;
        }

        $missing = 0;

        foreach ($ids as $id) {
            if (failed_jobs::forget($id)) {
                $out->line("Job falho {$id} apagado.");
            } else {
                $out->error("Job falho {$id} não encontrado.");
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
            "{$count} job(s) falho(s) apagado(s)"
            . ($older !== null ? " (falharam há mais de {$older})." : '.')
        );

        return 0;
    }

    /**
     * Valor de --nome=valor, ou null.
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
     * Argumentos que não são opção (ids ou 'all').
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
