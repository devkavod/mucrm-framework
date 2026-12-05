<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\scheduler;

/**
 * cron:run — coloca na fila os jobs cujo agendamento corresponde ao momento atual.
 * Erros são tratados pela application ("ERRO cron:run: …", código 1).
 */
final class cron_run_command
{
    /**
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        $out->line('[' . date('Y-m-d H:i:s') . '] cron:run start');

        (new scheduler())->run();

        $out->line('[' . date('Y-m-d H:i:s') . '] cron:run ok');

        return 0;
    }
}
