<?php

/**
 * Um processo do queue_processes_live_test.
 *
 *   php queue_process.php <operação> <fila> <banco> <raiz> <início>
 *
 * operação:  work      worker de verdade até a fila esvaziar
 *            unique    tenta enfileirar 20 jobs únicos
 *            schedule  o que o cron:run faz
 *            work_old  worker num Redis sem LMOVE (antes do 6.2)
 * fila:      redis, mysql, pgsql ou sqlsrv
 *
 * Imprime um JSON com o resultado.
 */

[, $operation, $store, $database, $root, $startAt] = $argv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/engine/core/helpers.php';
require __DIR__ . '/live_setup.php';

use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\scheduler;
use MUCRM\engine\queue\worker;
use MUCRM\shared\jobs\worker_fixture\logged_job;

\MUCRM\Tests\queue\live_setup($store, $database, $root);

foreach (glob($root . '/app/shared/jobs/*.php') ?: [] as $file) {
    require_once $file;
}

$driver = queue::driver();

// Todos os processos esperam o mesmo instante para começar.
while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$result = 0;

switch ($operation) {
    case 'work_old':
        (new ReflectionProperty($driver, 'hasLmove'))->setValue($driver, false);
        // continua em work
    case 'work':
        $result = (new worker(null, $driver))->work(['sleep' => 0, 'stop_when_empty' => true]);
        break;

    case 'unique':
        for ($i = 0; $i < 20; $i++) {
            $job                  = new logged_job(['name' => "fechamento-{$i}"]);
            $job->unique          = true;
            $job->uniqueByPayload = true;
            $result += queue::push($job) ? 1 : 0;
        }
        break;

    case 'schedule':
        (new scheduler())->run();
        break;
}

echo json_encode($result);
