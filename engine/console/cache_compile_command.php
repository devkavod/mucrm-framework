<?php

namespace MUCRM\engine\console;

use MUCRM\engine\foundation\autoload_runtime;

/**
 * cache:compile — joins the routes and the config files into ready files in
 * storage/framework/cache, so production does not read them all on every request.
 */
final class cache_compile_command
{
    /**
     * Runs the command.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        $extra = array_slice($argv, 2);

        if ($extra !== []) {
            $out->error('Unknown option: ' . $extra[0]);
            $out->error('Usage: php mucrm cache:compile');

            return 1;
        }

        $out->line('Compiling routes and config...');

        autoload_runtime::compile_cache();

        $out->line('Cache written to storage/framework/cache');
        about_command::warn_missing_address($out);

        return 0;
    }
}
