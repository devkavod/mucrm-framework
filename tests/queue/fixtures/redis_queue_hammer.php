<?php

/**
 * Um worker do teste de concorrência da fila Redis (redis_queue_live_test).
 *
 *   php redis_queue_hammer.php <fila> <início> <host> <porta> <banco>
 *
 * Pega jobs da fila (reserve + delete) até ela esvaziar e imprime, em JSON, os ids
 * que este processo pegou. início = microtime(true) em que todos começam juntos.
 */

[, $queueName, $startAt, $host, $port, $database] = $argv + array_fill(0, 6, '');

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/engine/core/helpers.php';

use MUCRM\engine\core\config;
use MUCRM\engine\queue\redis_queue;

config::set('system.redis.default', ['host' => $host, 'port' => (int) $port, 'timeout' => 5, 'database' => (int) $database]);

$driver = new redis_queue();

// Todos os processos esperam o mesmo instante para começar.
while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$ids = [];

while (($row = $driver->reserve($queueName)) !== null) {
    $ids[] = (string) $row->id;
    $driver->delete($row);
}

echo json_encode($ids);
