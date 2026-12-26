<?php

/**
 * Um processo do cache_atomic_test.
 *
 *   php cache_atomic_process.php <driver> <operação> <vezes> <início> <raiz>
 *
 * operação:  lock      pega a trava, soma 1 lendo e gravando (sem atomicidade), solta com forget_if
 *            increment soma no contador
 *            metrics   soma uma métrica e grava
 *            prune     apaga os arquivos vencidos sem parar
 */

[, $driver, $operation, $times, $startAt, $root] = $argv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/engine/core/helpers.php';

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\console\cache_prune_command;
use MUCRM\engine\console\output;
use MUCRM\engine\core\config;
use MUCRM\engine\telemetry\metrics;

(new ReflectionProperty(\MUCRM\engine\core\kernel::class, 'base_path'))->setValue(null, $root);
config::set('system.cache.default', $driver);
config::set('system.redis.default', ['host' => getenv('MUCRM_TEST_REDIS_HOST'), 'port' => (int) (getenv('MUCRM_TEST_REDIS_PORT') ?: 6379), 'timeout' => 5, 'database' => 10]);

$store = cache_manager::store('atomic');

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

for ($i = 0; $i < (int) $times; $i++) {
    switch ($operation) {
        case 'lock':
            $owner = bin2hex(random_bytes(8));

            while (!$store->add_seconds('lock', $owner, 10)) {
                usleep(random_int(100, 1500));
            }

            $store->set_seconds('total', (int) $store->get('total') + 1, 60);

            if (!$store->forget_if('lock', $owner)) {
                throw new RuntimeException('a trava não era mais deste processo');
            }
            break;

        case 'increment':
            $store->increment_seconds('hits', 60);
            break;

        case 'metrics':
            metrics::enable(true);
            metrics::increment('orders_total', ['channel' => 'site']);
            metrics::timing('order_ms', 20);
            metrics::flush();
            break;

        case 'prune':
            (new cache_prune_command())->handle(['mucrm', 'cache:prune'], output::buffer());
            break;
    }
}

echo 'ok';
