<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\worker;

/**
 * jobs:run — processa os jobs pendentes da fila (até o limite do worker).
 * Erros são tratados pela application ("ERRO jobs:run: …", código 1).
 */
final class jobs_run_command
{
    /**
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run start');

        (new worker())->run();

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:run ok');

        return 0;
    }
}
