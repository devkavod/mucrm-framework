<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * serve — servidor de desenvolvimento (o servidor embutido do PHP).
 *
 *   php mucrm serve                         http://127.0.0.1:8000
 *   php mucrm serve --port=8080
 *   php mucrm serve --host=0.0.0.0          acessível pela rede
 *
 * Serve a pasta public/ e manda para o index.php tudo que não é um arquivo de lá
 * (o roteador fica em resources/server.php do framework). Só para desenvolvimento.
 */
final class serve_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $host = '127.0.0.1';
        $port = '8000';

        foreach (array_slice($argv, 2) as $argument) {
            if (preg_match('/^--host=([A-Za-z0-9.\-:\[\]]+)$/', $argument, $match)) {
                $host = $match[1];
            } elseif (preg_match('/^--port=(\d{1,5})$/', $argument, $match)) {
                $port = $match[1];
            } else {
                $out->error('Uso: php mucrm serve [--host=127.0.0.1] [--port=8000]');

                return 1;
            }
        }

        $public = kernel::base_path('public');

        if (!is_file($public . '/index.php')) {
            $out->error('ERRO: public/index.php não encontrado.');

            return 1;
        }

        $router = dirname(__DIR__, 2) . '/resources/server.php';

        $out->line("Servidor de desenvolvimento em http://{$host}:{$port} (Ctrl+C para parar)");

        passthru(
            escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg("{$host}:{$port}")
            . ' -t ' . escapeshellarg($public) . ' ' . escapeshellarg($router),
            $code
        );

        return (int) $code;
    }
}
