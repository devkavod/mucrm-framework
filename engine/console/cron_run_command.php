<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\scheduler;
use MUCRM\engine\support\clock;

/**
 * cron:run — coloca na fila os jobs cujo agendamento corresponde ao momento atual.
 * Erros são tratados pela application ("ERRO cron:run: …", código 1).
 */
final class cron_run_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        $now = clock::format('Y-m-d H:i:s');

        if (\MUCRM\engine\foundation\maintenance::active()) {
            $out->line('[' . $now . '] cron:run: aplicação em manutenção, nada foi agendado (php mucrm up para voltar)');

            return 0;
        }

        $out->line('[' . $now . '] cron:run start');

        (new scheduler())->run();

        $out->line('[' . clock::format('Y-m-d H:i:s') . '] cron:run ok');

        return 0;
    }
}
