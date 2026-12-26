<?php

/**
 * Configuração usada pelo queue_processes_live_test e pelos processos que ele sobe
 * (queue_process.php): os dois lados precisam enxergar a mesma fila e o mesmo cache.
 */

namespace MUCRM\Tests\queue;

use MUCRM\engine\core\config;
use MUCRM\engine\core\kernel;
use MUCRM\engine\support\redis_connection;

/** Banco do Redis destes testes. */
const LIVE_REDIS_DATABASE = 11;

/** @param string $store redis, mysql, pgsql ou sqlsrv */
function live_setup(string $store, string $database, string $root): void
{
    (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, str_replace('\\', '/', $root));

    config::set('system.app_key', 'test-key-queue-processes');
    config::set('system.debug', false);

    if ($store === 'redis') {
        config::set('system.redis.default', [
            'host'     => getenv('MUCRM_TEST_REDIS_HOST'),
            'port'     => (int) (getenv('MUCRM_TEST_REDIS_PORT') ?: 6379),
            'timeout'  => 5,
            'database' => LIVE_REDIS_DATABASE,
        ]);
        config::set('system.queue.default', 'redis');
        config::set('system.cache.default', 'redis');
        redis_connection::flush_for_test();

        return;
    }

    $env = 'MUCRM_TEST_' . strtoupper($store);
    $dsn = (string) getenv("{$env}_DSN");

    preg_match('/(?:host|Server)=([^;,]+)/i', $dsn, $host);
    preg_match('/(?:port=|Server=[^;,]+,)(\d+)/i', $dsn, $port);

    config::set('system.queue.default', 'database');
    config::set('system.cache.default', 'file');
    config::set('system.database.default', $store);
    config::set("system.database.{$store}.connection", [
        'host'     => $host[1] ?? '127.0.0.1',
        'port'     => $port[1] ?? '',
        'database' => $database,
        'username' => (string) getenv("{$env}_USER"),
        'password' => (string) getenv("{$env}_PASS"),

        'trust_server_certificate' => true,
    ]);
}

namespace MUCRM\shared\jobs\worker_fixture;

use MUCRM\engine\core\kernel;
use MUCRM\engine\queue\job;

/**
 * Anota em ran.log cada execução ("nome pid"). Opções em data:
 *   crash        derruba o processo no meio do handle(), como faria a falta de memória
 *   first_sleep  na primeira vez, dorme esses segundos depois de anotar
 */
class logged_job extends job
{
    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [0];

    public function handle(): void
    {
        $file  = kernel::base_path('ran.log');
        $name  = (string) $this->data['name'];
        $first = !str_contains((string) @file_get_contents($file), "{$name} ");

        file_put_contents($file, $name . ' ' . getmypid() . "\n", FILE_APPEND | LOCK_EX);

        if (!empty($this->data['crash'])) {
            exit(9);
        }

        if ($first && !empty($this->data['first_sleep'])) {
            sleep((int) $this->data['first_sleep']);
        }

        usleep(random_int(0, 3000));
    }
}
