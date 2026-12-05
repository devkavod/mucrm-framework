<?php

namespace MUCRM\engine\console;

/**
 * cache:clear — remove o cache de views e o cache do framework.
 *
 * Não depende do engine inicializado (usa kernel::base_path(), que lê MUCRM_BASE_PATH
 * definido pelo autoload do projeto), para funcionar mesmo com configuração ou licença
 * indisponíveis.
 *
 * Preserva o cache assinado da licença: apagá-lo obriga o site a revalidar a licença
 * no servidor da MUCRM na próxima requisição e, se a validação falhar, o site sai do ar.
 */
final class cache_clear_command
{
    /** Cache da licença (ver autoload_runtime::boot()). */
    private const LICENSE_CACHE = 'session_meta_data.cache';

    /**
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        // kernel::base_path() usa MUCRM_BASE_PATH quando definido e, sem ele, MUCRM_ROOT/CWD.
        $base = rtrim(str_replace('\\', '/', \MUCRM\engine\core\kernel::base_path()), '/');

        foreach (glob($base . '/storage/cache/views/*.php') ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob($base . '/storage/framework/cache/*.{cache,php}', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file) && basename($file) !== self::LICENSE_CACHE) {
                @unlink($file);
            }
        }

        $out->line('Cache limpo.');

        return 0;
    }
}
