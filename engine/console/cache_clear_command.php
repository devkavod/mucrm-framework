<?php

namespace MUCRM\engine\console;

/**
 * cache:clear — remove o cache de views e o cache do framework.
 *
 * Não depende do engine inicializado (usa kernel::base_path(), que lê MUCRM_BASE_PATH
 * definido pelo autoload do projeto), para funcionar mesmo com configuração indisponível.
 */
final class cache_clear_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        // kernel::base_path() usa MUCRM_BASE_PATH quando definido e, sem ele, MUCRM_ROOT/CWD.
        $base = rtrim(str_replace('\\', '/', \MUCRM\engine\core\kernel::base_path()), '/');

        foreach (glob($base . '/storage/cache/views/*.php') ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob($base . '/storage/framework/cache/*.{cache,php}', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $out->line('Cache limpo.');

        return 0;
    }
}
