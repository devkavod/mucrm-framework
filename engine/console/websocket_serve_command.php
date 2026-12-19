<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\worker;
use MUCRM\engine\support\app_key;
use MUCRM\engine\websocket\server;
use MUCRM\engine\websocket\websocket;

/**
 * websocket:serve: the process that keeps the browsers connected (websocket\server). It
 * stays up, so in production supervisor or systemd takes care of it, as with jobs:work.
 *
 *   php mucrm websocket:serve
 *   php mucrm websocket:serve --host=0.0.0.0 --port=8090   instead of system.websocket
 *   php mucrm websocket:serve --max-connections=500        lower than what PHP can hold
 *
 * php mucrm jobs:restart (after a deploy) and key:rotate restart it as well. On SIGTERM it
 * says goodbye to the browsers, which connect again by themselves.
 */
final class websocket_serve_command
{
    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        $host  = (string) config('system.websocket.host', '127.0.0.1');
        $port  = (int) config('system.websocket.port', 8090);
        $limit = null;

        foreach (array_slice($argv, 2) as $argument) {
            if (preg_match('/^--host=([A-Za-z0-9.\-:\[\]]+)$/D', $argument, $match)) {
                $host = $match[1];
            } elseif (preg_match('/^--port=(\d{1,5})$/D', $argument, $match)) {
                $port = (int) $match[1];
            } elseif (preg_match('/^--max-connections=([1-9]\d{0,5})$/D', $argument, $match)) {
                $limit = (int) $match[1];
            } else {
                $out->error('Usage: php mucrm websocket:serve [--host=127.0.0.1] [--port=8090] [--max-connections=500]');

                return 1;
            }
        }

        if (!websocket::enabled()) {
            $out->error('WebSocket is off: set WEBSOCKET_ENABLED=true in .env (and the websocket block in config/system.php).');

            return 1;
        }

        if (app_key::current() === null) {
            $out->error('APP_KEY is empty: run php mucrm key:generate.');

            return 1;
        }

        $startedAt = microtime(true);
        $server    = new server($host, $port, $limit);
        $server->listen();

        $this->stop_on_signals($server);

        $this->say($out, "websocket:serve up at {$server->address()} (up to {$server->limit()} connections)");

        $server->run(static fn (): bool => worker::restart_requested_after($startedAt));

        $this->say($out, 'websocket:serve stopped');

        return 0;
    }

    private function say(output $out, string $text): void
    {
        $out->line('[' . date('Y-m-d H:i:s') . '] ' . $text);
    }

    private function stop_on_signals(server $server): void
    {
        if (!worker::supports_signals()) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, static fn () => $server->stop());
        }
    }
}
