<?php

namespace MUCRM\engine\console;

use MUCRM\engine\foundation\autoload_runtime;

/**
 * cache:compile — gera o cache de rotas e configurações em storage/framework/cache.
 */
final class cache_compile_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        $out->line('Compilando rotas e configuracoes...');

        autoload_runtime::compile_cache();

        $out->line('Cache gerado em storage/framework/cache');

        return 0;
    }
}
