<?php

namespace MUCRM\engine\console;

use MUCRM\engine\foundation\maintenance;

/**
 * down e up — liga e desliga o modo manutenção.
 *
 *   php mucrm down                      o site responde 503 (página errors.503)
 *   php mucrm down --secret             gera um segredo: /{segredo} libera o acesso
 *   php mucrm down --secret=deploy-42   usa este segredo
 *   php mucrm down --retry=60           manda Retry-After: 60
 *   php mucrm up                        volta ao ar
 *
 * Rodar down de novo troca as opções. Em manutenção, cron:run e jobs:run não executam
 * nada; os comandos de migrations e os demais funcionam normalmente.
 */
final class maintenance_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        return application::command_name($argv) === 'up'
            ? $this->up(array_slice($argv, 2), $out)
            : $this->down(array_slice($argv, 2), $out);
    }

    /** @param list<string> $args */
    private function down(array $args, output $out): int
    {
        $secret = null;
        $retry  = null;

        foreach ($args as $arg) {
            if ($arg === '--secret') {
                $secret = maintenance::generate_secret();
            } elseif (str_starts_with($arg, '--secret=')) {
                $secret = substr($arg, 9);
            } elseif (str_starts_with($arg, '--retry=') && ctype_digit(substr($arg, 8)) && (int) substr($arg, 8) > 0) {
                $retry = (int) substr($arg, 8);
            } else {
                $out->error('ERRO: opção inválida: ' . $arg);
                $out->error('Uso: php mucrm down [--secret | --secret=valor] [--retry=segundos]');

                return 1;
            }
        }

        $wasDown = maintenance::active();

        try {
            maintenance::enable($secret, $retry);
        } catch (\Throwable $e) {
            $out->error('ERRO: ' . $e->getMessage());

            return 1;
        }

        $out->line($wasDown
            ? 'A aplicação já estava em manutenção; as opções foram atualizadas.'
            : 'Aplicação em modo manutenção: o site responde 503 e os jobs não rodam.');

        if ($secret !== null) {
            $out->line("Acesso liberado em: /{$secret} (vale para o navegador que abrir esse endereço)");
        }

        $out->line('Para voltar ao ar: php mucrm up');

        return 0;
    }

    /** @param list<string> $args */
    private function up(array $args, output $out): int
    {
        if ($args !== []) {
            $out->error('ERRO: opção inválida: ' . implode(' ', $args));
            $out->error('Uso: php mucrm up');

            return 1;
        }

        try {
            $wasDown = maintenance::disable();
        } catch (\Throwable $e) {
            $out->error('ERRO: ' . $e->getMessage());

            return 1;
        }

        $out->line($wasDown ? 'A aplicação voltou ao ar.' : 'A aplicação não estava em manutenção.');

        return 0;
    }
}
