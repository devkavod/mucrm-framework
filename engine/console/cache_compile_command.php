<?php

namespace MUCRM\engine\console;

use MUCRM\engine\foundation\autoload_runtime;

/**
 * cache:compile — gera o cache de rotas e configurações em storage/framework/cache.
 */
final class cache_compile_command
{
    /**
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        $out->line('Compilando rotas e configuracoes...');

        // O CLI original chamava compileCache(), que não existe; o método é compile_cache().
        autoload_runtime::compile_cache();

        $out->line('Cache gerado em storage/framework/cache');

        return 0;
    }
}
