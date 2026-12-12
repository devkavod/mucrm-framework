<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * php mucrm docker — publica o compose (Redis + banco do projeto) e sobe os containers.
 * O PHP continua na máquina. Sem Docker instalado, só publica os arquivos.
 *
 *   php mucrm docker
 *   php mucrm docker --publish-only
 */
final class docker_command
{
    /**
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        $publishOnly = in_array('--publish-only', $argv, true);
        $root        = kernel::base_path();
        $stubs       = dirname(__DIR__, 2) . '/stubs/docker';

        $driver = 'mysql';

        if (function_exists('config')) {
            $configured = config('system.database.default');

            if (is_string($configured) && $configured !== '') {
                $driver = strtolower($configured);
            }
        }

        if ($driver === 'dblib') {
            $driver = 'sqlsrv';
        }

        if (!in_array($driver, ['mysql', 'pgsql', 'sqlsrv'], true)) {
            $driver = 'mysql';
        }

        $compose = $this->build_compose($stubs, $driver);
        $target  = $root . '/docker-compose.yml';

        if (!is_file($target)) {
            if (file_put_contents($target, $compose) === false) {
                $out->error('Não foi possível gravar docker-compose.yml');

                return 1;
            }

            $out->line('  criado   docker-compose.yml (Redis + ' . $driver . ')');
        } else {
            $out->line('  existe   docker-compose.yml (não sobrescrito)');
        }

        $this->ensure_env_hints($root, $driver, $out);

        if ($publishOnly) {
            $out->line('  pronto   use: docker compose up -d');

            return 0;
        }

        if (!$this->docker_available()) {
            $out->error('Docker não encontrado no PATH. Os arquivos foram publicados; suba com: docker compose up -d');

            return 1;
        }

        $out->line('  subindo  docker compose up -d');
        $code = 0;
        passthru('docker compose -f ' . escapeshellarg($target) . ' up -d', $code);

        if ($code !== 0) {
            $out->error('docker compose terminou com código ' . $code);

            return $code;
        }

        $out->line('  ok       Redis em 127.0.0.1:' . ($this->env('REDIS_PORT', '6379')));
        $out->line('           Defina CACHE_DRIVER/QUEUE_DRIVER/SESSION_DRIVER=redis e REDIS_HOST=127.0.0.1 no .env');

        return 0;
    }

    private function build_compose(string $stubs, string $driver): string
    {
        $base = (string) file_get_contents($stubs . '/docker-compose.yml');
        $db   = (string) file_get_contents($stubs . '/docker-compose.' . $driver . '.yml');

        // Junta serviços Redis + banco num único compose.
        $baseServices = $this->extract_services_block($base);
        $dbServices   = $this->extract_services_block($db);
        $volumes      = array_unique(array_merge(
            $this->extract_volume_names($base),
            $this->extract_volume_names($db)
        ));

        $yml = "# Gerado por: php mucrm docker\n";
        $yml .= "# PHP continua na máquina; Redis e {$driver} sobem aqui.\n";
        $yml .= "services:\n";
        $yml .= $baseServices . "\n" . $dbServices . "\n";
        $yml .= "volumes:\n";

        foreach ($volumes as $volume) {
            $yml .= "  {$volume}:\n";
        }

        return $yml;
    }

    private function extract_services_block(string $yml): string
    {
        if (!preg_match('/^services:\s*\n(.*?)(?=^volumes:|\z)/ms', $yml, $m)) {
            return '';
        }

        return rtrim($m[1]);
    }

    /**
     * @return list<string>
     */
    private function extract_volume_names(string $yml): array
    {
        if (!preg_match('/^volumes:\s*\n(.*)/ms', $yml, $m)) {
            return [];
        }

        preg_match_all('/^\s{2}([a-zA-Z0-9_]+):\s*$/m', $m[1], $names);

        return $names[1] ?? [];
    }

    private function ensure_env_hints(string $root, string $driver, output $out): void
    {
        $envPath = $root . '/.env';

        if (!is_file($envPath)) {
            return;
        }

        $env = (string) file_get_contents($envPath);
        $hints = [
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '6379',
        ];

        $added = [];

        foreach ($hints as $key => $value) {
            if (!preg_match('/^' . preg_quote($key, '/') . '=/m', $env)) {
                $env .= ($env !== '' && !str_ends_with($env, "\n") ? "\n" : '') . "{$key}={$value}\n";
                $added[] = $key;
            }
        }

        if ($added !== []) {
            file_put_contents($envPath, $env);
            $out->line('  .env     + ' . implode(', ', $added));
        }
    }

    private function docker_available(): bool
    {
        $code = 0;
        @exec('docker compose version 2>&1', $output, $code);

        return $code === 0;
    }

    private function env(string $key, string $default): string
    {
        if (function_exists('env')) {
            $value = env($key, $default);

            return is_scalar($value) ? (string) $value : $default;
        }

        return $default;
    }
}
