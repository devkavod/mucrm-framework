<?php

namespace MUCRM\engine\console;

use MUCRM\engine\queue\job;
use MUCRM\engine\support\log;

/**
 * Roda pela fila um comando do app agendado (command::schedule()). O cron:run só põe na
 * fila: o comando roda no worker, com o log da saída e a falha registrada como a de
 * qualquer job (php mucrm jobs:failed).
 *
 * Só comandos do app: um payload nunca roda migrate:fresh nem outro comando do framework.
 *
 * Payload: ['command' => 'financeiro:fechar-mes', 'arguments' => ['--mes=anterior']].
 */
final class run_command_job extends job
{
    /** Um comando (fechar o mês, importar) nem sempre pode rodar duas vezes: uma tentativa. */
    public int $tries = 1;

    /** Linhas da saída guardadas no log. */
    private const LOG_LINES = 50;

    public function handle(): void
    {
        $name      = (string) ($this->data['command'] ?? '');
        $arguments = array_values(array_map('strval', (array) ($this->data['arguments'] ?? [])));

        $application = new application();

        if (!$application->is_schedulable($name)) {
            throw new \RuntimeException("Comando do app não encontrado: [{$name}].");
        }

        $out   = output::buffer();
        $start = microtime(true);
        $code  = $application->run(['mucrm', $name, ...$arguments], $out);

        $lines = array_map(
            static fn (array $line): string => ($line['stream'] === output::ERR ? '! ' : '') . $line['text'],
            $out->lines()
        );

        $context = [
            'command' => $name,
            'code'    => $code,
            'seconds' => round(microtime(true) - $start, 2),
            'output'  => array_slice($lines, -self::LOG_LINES),
        ];

        if ($code !== 0) {
            log::error("Comando agendado {$name} terminou com o código {$code}.", $context);

            $errors = array_values(array_filter($out->lines(), static fn (array $line): bool => $line['stream'] === output::ERR && $line['text'] !== ''));
            $last   = $errors === [] ? '' : ': ' . end($errors)['text'];

            throw new \RuntimeException("{$name} terminou com o código {$code}{$last}");
        }

        log::info("Comando agendado {$name} terminou.", $context);
    }
}
