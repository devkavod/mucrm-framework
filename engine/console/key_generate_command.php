<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * key:generate — gera a app_key em config/system.php.
 *
 *   php mucrm key:generate          grava uma chave nova, se a app_key estiver vazia
 *   php mucrm key:generate --show   só mostra uma chave, sem gravar
 *
 * Uma app_key já definida nunca é trocada: ela assina os jobs da fila, e trocar a chave
 * invalida os que estão esperando. Para gerar outra, apague o valor atual e rode de novo.
 *
 * Não inicializa o engine: funciona antes de o banco estar configurado.
 */
final class key_generate_command
{
    private const KEY = "/^([ \\t]*(['\"])app_key\\2[ \\t]*=>[ \\t]*)(['\"])(.*?)\\3/m";

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $args = array_slice($argv, 2);
        $key  = bin2hex(random_bytes(32));

        if ($args === ['--show']) {
            $out->line($key);

            return 0;
        }

        if ($args !== []) {
            $out->error('ERRO: opção desconhecida: ' . implode(' ', $args));
            $out->error('Uso: php mucrm key:generate [--show]');

            return 1;
        }

        $path   = kernel::base_path('config/system.php');
        $source = is_file($path) ? (string) file_get_contents($path) : '';

        if (!preg_match(self::KEY, $source, $match)) {
            $out->error("ERRO: não encontrei 'app_key' em config/system.php. Acrescente:");
            $out->error("  'app_key' => '{$key}',");

            return 1;
        }

        if ($match[4] !== '') {
            $out->error('A app_key já está definida em config/system.php. Nada foi alterado.');
            $out->error('Ela assina os jobs da fila: trocar a chave invalida os que estão esperando.');
            $out->error('Para gerar outra, apague o valor atual e rode de novo.');

            return 1;
        }

        $updated = preg_replace_callback(
            self::KEY,
            static fn (array $m): string => $m[1] . $m[3] . $key . $m[3],
            $source,
            1
        );

        if (!is_string($updated) || file_put_contents($path, $updated) === false) {
            $out->error('ERRO: não foi possível gravar config/system.php.');

            return 1;
        }

        $out->line('app_key gerada em config/system.php.');

        return 0;
    }
}
