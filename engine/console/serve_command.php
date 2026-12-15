<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * serve — development server (PHP's built-in server).
 *
 *   php mucrm serve                         http://127.0.0.1:8000
 *   php mucrm serve --port=8080
 *   php mucrm serve --host=0.0.0.0          reachable on the network
 *
 * Serves the public/ folder and sends to index.php anything that is not a file there
 * (the router lives in the framework's resources/server.php). Development only.
 */
final class serve_command
{
    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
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
                $out->error('Usage: php mucrm serve [--host=127.0.0.1] [--port=8000]');

                return 1;
            }
        }

        $public = kernel::base_path('public');

        if (!is_file($public . '/index.php')) {
            $out->error('ERROR: public/index.php not found.');

            return 1;
        }

        $router = dirname(__DIR__, 2) . '/resources/server.php';

        $out->line("Development server at http://{$host}:{$port} (Ctrl+C to stop)");

        passthru(
            escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg("{$host}:{$port}")
            . ' -t ' . escapeshellarg($public) . ' ' . escapeshellarg($router),
            $code
        );

        return (int) $code;
    }
}
