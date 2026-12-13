<?php

namespace MUCRM\engine\console;

use InvalidArgumentException;
use MUCRM\engine\queue\worker;

/**
 * jobs:work: worker que fica de pé, para rodar sob supervisor, systemd ou Kubernetes
 * (no lugar do jobs:run no cron).
 *
 *   php mucrm jobs:work
 *   php mucrm jobs:work --queue=high,default,low   high esvazia antes de default, que esvazia antes de low
 *   php mucrm jobs:work --sleep=3                  segundos de espera quando a fila está vazia
 *   php mucrm jobs:work --max-time=3600            sai depois de 1 hora (o supervisor sobe outro)
 *   php mucrm jobs:work --memory=128               sai ao passar de 128 MB
 *   php mucrm jobs:work --max-jobs=1000            sai depois de 1000 jobs
 *   php mucrm jobs:work --stop-when-empty          sai quando a fila esvaziar
 *
 * No SIGTERM (deploy, docker stop, kubectl), com a extensão pcntl, o job atual
 * termina antes de o processo sair. Em manutenção (php mucrm down), espera sem
 * pegar jobs.
 */
final class jobs_work_command
{
    /**
     * Opções numéricas aceitas e a chave correspondente em worker::work().
     */
    private const NUMERIC = [
        'sleep'    => 'sleep',
        'max-time' => 'max_time',
        'memory'   => 'memory',
        'max-jobs' => 'max_jobs',
    ];

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        [$queue, $options] = self::parse(array_slice($argv, 2));

        $worker = new worker($queue);
        $queues = $worker->queues();

        $out->line(
            '[' . date('Y-m-d H:i:s') . '] jobs:work de pé'
            . ($queues !== null ? ' (filas ' . implode(' > ', $queues) . ')' : ' (todas as filas)')
            . (worker::supports_signals() ? '' : '; sem pcntl, o SIGTERM interrompe o job atual')
        );

        $reason = $worker->work($options);

        $out->line('[' . date('Y-m-d H:i:s') . '] jobs:work saiu: ' . self::reason_text($reason));

        return 0;
    }

    /**
     * Lê --queue= e as opções numéricas.
     *
     * @param list<string> $args
     * @return array{0: string|null, 1: array<string, int|bool>}
     *
     * @throws InvalidArgumentException Opção desconhecida ou valor que não é número inteiro.
     */
    public static function parse(array $args): array
    {
        $queue   = null;
        $options = [];

        foreach ($args as $arg) {
            if ($arg === '--stop-when-empty') {
                $options['stop_when_empty'] = true;

                continue;
            }

            if (!preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)) {
                throw new InvalidArgumentException("Opção desconhecida: {$arg}");
            }

            [, $name, $value] = $m;

            if ($name === 'queue') {
                $queue = trim($value) !== '' ? $value : null;

                continue;
            }

            if (!isset(self::NUMERIC[$name])) {
                throw new InvalidArgumentException("Opção desconhecida: --{$name}");
            }

            if (!ctype_digit($value)) {
                throw new InvalidArgumentException("--{$name} precisa ser um número inteiro (recebido: {$value}).");
            }

            $options[self::NUMERIC[$name]] = (int) $value;
        }

        return [$queue, $options];
    }

    private static function reason_text(string $reason): string
    {
        return match ($reason) {
            'stopped'  => 'pedido de parada (sinal)',
            'max_time' => 'chegou no --max-time',
            'memory'   => 'chegou no --memory',
            'max_jobs' => 'chegou no --max-jobs',
            'empty'    => 'fila vazia (--stop-when-empty)',
            'restart'  => 'pedido de reinício (jobs:restart)',
            default    => $reason,
        };
    }
}
