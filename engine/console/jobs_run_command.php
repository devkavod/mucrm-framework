<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\worker;

/**
 * jobs:run — processa os jobs pendentes da fila (até o limite do worker).
 * Erros são tratados pela application ("ERRO jobs:run: …", código 1).
 *
 *   php mucrm jobs:run                 → todas as filas
 *   php mucrm jobs:run --queue=email   → só a fila email (coluna queue)
 *   php mucrm jobs:run --queue=high,default → high esvazia antes de default
 *
 * Para um worker que fica de pé (supervisor, systemd), use jobs:work.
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

        // Em manutenção (php mucrm down), os jobs esperam na fila: o deploy pode estar
        // trocando o código ou o banco.
        if (\MUCRM\engine\foundation\maintenance::active()) {
            $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run: aplicação em manutenção, os jobs continuam na fila (php mucrm up para voltar)');

            return 0;
        }

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run start' . ($queue !== null ? " (fila {$queue})" : ''));

        (new worker($queue))->run();

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run ok');

        return 0;
    }
}
