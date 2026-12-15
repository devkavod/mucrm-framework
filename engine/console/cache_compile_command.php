<?php

namespace MUCRM\engine\console;

use MUCRM\engine\foundation\autoload_runtime;

/**
 * cache:compile — builds the route and config cache in storage/framework/cache.
 */
final class cache_compile_command
{
    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        $out->line('Compiling routes and config...');

        autoload_runtime::compile_cache();

        $out->line('Cache written to storage/framework/cache');

        return 0;
    }
}
