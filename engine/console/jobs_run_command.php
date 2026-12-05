<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\worker;

/**
 * jobs:run — processa os jobs pendentes da fila (até o limite do worker).
 * Erros são tratados pela application ("ERRO jobs:run: …", código 1).
 *
 *   php mucrm jobs:run                 → todas as filas
 *   php mucrm jobs:run --queue=email   → só a fila email (coluna queue)
 */
final class jobs_run_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        $queue = null;

        foreach (array_slice($argv, 2) as $arg) {
            if (str_starts_with($arg, '--queue=')) {
                $queue = trim(substr($arg, strlen('--queue='))) ?: null;
            }
        }

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run start' . ($queue !== null ? " (fila {$queue})" : ''));

        (new worker($queue))->run();

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run ok');

        return 0;
    }
}
