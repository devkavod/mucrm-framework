<?php

/**
 * Um processo do teste de concorrência do cache (cache_concurrency_test).
 *
 *   php cache_hammer.php <driver> <operação> <chave> <vezes> <início> <raiz> [host] [porta]
 *
 * driver:    file | redis
 * operação:  add       tenta pegar <vezes> travas (<chave>-0, <chave>-1...) e conta quantas ganhou
 *            increment soma <vezes> no contador (increment_seconds)
 *            batch     marca <vezes> jobs terminados no mesmo lote
 * início:    microtime(true) em que todos os processos começam juntos
 *
 * Imprime um JSON com o resultado deste processo.
 */

[, $driver, $operation, $key, $times, $startAt, $root] = $argv + array_fill(0, 7, '');
$host = $argv[7] ?? '127.0.0.1';
$port = (int) ($argv[8] ?? 6379);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

(new ReflectionProperty(\MUCRM\engine\core\kernel::class, 'base_path'))->setValue(null, str_replace('\\', '/', $root));

require_once dirname(__DIR__, 3) . '/engine/core/helpers.php';

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\queue\batch;

config::set('system.cache.default', $driver);
config::set('system.redis.default', ['host' => $host, 'port' => $port, 'timeout' => 5]);

$store = cache_manager::store('hammer');

// Todos os processos esperam o mesmo instante para começar.
while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$result = ['wins' => 0, 'last' => 0];

for ($i = 0; $i < (int) $times; $i++) {
    switch ($operation) {
        case 'add':
            // Todos os processos passam pelas mesmas chaves na mesma ordem e disputam cada uma.
            $result['wins'] += $store->add_seconds("{$key}-{$i}", getmypid(), 30) ? 1 : 0;
            break;

        case 'increment':
            $result['last'] = $store->increment_seconds($key, 60);
            break;

        case 'batch':
            batch::record_finished($key);
            break;
    }
}

echo json_encode($result);
