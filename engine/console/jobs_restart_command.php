<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\worker;

/**
 * jobs:restart — pede que cada jobs:work de pé saia depois do job atual. O supervisor
 * (ou systemd) sobe outro, já com o código e a configuração novos.
 *
 *   php mucrm jobs:restart
 *
 * Rode depois de um deploy ou de trocar o .env. O pedido fica em
 * storage/framework/queue-restart: com vários servidores, rode em cada um.
 */
final class jobs_restart_command
{
    /**
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Uso: php mucrm jobs:restart');

            return 1;
        }

        worker::request_restart();

        $out->line('Pedido de reinício enviado: cada jobs:work sai depois do job atual e o supervisor sobe outro.');

        return 0;
    }
}
