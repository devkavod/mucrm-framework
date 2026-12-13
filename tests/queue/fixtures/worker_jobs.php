<?php

/**
 * Jobs dos testes do worker. Ficam em MUCRM\shared\jobs porque o worker só executa
 * jobs da aplicação (MUCRM\shared\jobs, MUCRM\modules, MUCRM\Jobs).
 */

namespace MUCRM\shared\jobs\worker_fixture;

use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\worker;
use RuntimeException;

/**
 * Estado compartilhado entre o teste e os jobs.
 */
final class worker_probe
{
    /** @var list<string> Nome de cada job executado, em ordem. */
    public static array $ran = [];

    /** @var list<string> Jobs que chegaram ao fim do handle(). */
    public static array $finished = [];

    /** Worker em execução (para o job pedir parada, como faria um SIGTERM). */
    public static ?worker $worker = null;

    /** Com true, os jobs com fail_while_broken falham (o "defeito" ainda não foi corrigido). */
    public static bool $broken = false;

    public static function reset(): void
    {
        self::$ran      = [];
        self::$finished = [];
        self::$worker   = null;
        self::$broken   = false;
    }
}

/**
 * Registra a execução. Opções em data:
 *   name      nome registrado em worker_probe::$ran
 *   dispatch  [nome, fila]: enfileira outro job durante o handle
 *   stop      pede a parada do worker no meio do job
 *   sigterm   manda SIGTERM ao próprio processo no meio do job (pcntl/posix)
 *   fail      lança exceção
 *   fail_while_broken  lança exceção enquanto worker_probe::$broken for true
 */
final class recorded_job extends job
{
    public int $tries = 1;

    public function handle(): void
    {
        $name = (string) ($this->data['name'] ?? '?');

        worker_probe::$ran[] = $name;

        if (isset($this->data['dispatch'])) {
            [$next, $queue] = $this->data['dispatch'];

            $job        = new self(['name' => $next]);
            $job->queue = $queue;

            queue::push($job);
        }

        if (!empty($this->data['stop'])) {
            worker_probe::$worker?->stop();
        }

        if (!empty($this->data['sigterm'])) {
            posix_kill(getmypid(), SIGTERM);
            // O sinal chega enquanto o job ainda trabalha.
            usleep(100000);
        }

        if (!empty($this->data['fail_while_broken']) && worker_probe::$broken) {
            throw new RuntimeException("falha proposital em {$name}");
        }

        if (!empty($this->data['fail'])) {
            throw new RuntimeException("falha proposital em {$name}");
        }

        worker_probe::$finished[] = $name;
    }
}
