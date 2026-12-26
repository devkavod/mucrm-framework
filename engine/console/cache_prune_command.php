<?php

namespace MUCRM\engine\console;

use MUCRM\engine\cache\file_cache;
use MUCRM\engine\core\kernel;

/**
 * cache:prune — deletes the files of storage/framework/cache that have already expired.
 *
 *   php mucrm cache:prune
 *
 * The file cache does not delete a value when it expires, so the folder only grows: every
 * login limit, saved answer and cached page leaves a file there. Run it once a day on the
 * server cron:
 *
 *   30 4 * * * php /path/to/project/mucrm cache:prune
 *
 * What has not expired stays, so it can run with the site up. With Redis there is nothing to
 * do: it deletes expired keys by itself.
 */
final class cache_prune_command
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
        $root    = kernel::base_path('storage/framework/cache');
        $deleted = 0;

        if (is_dir($root)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->getExtension() === 'cache' && file_cache::delete_expired_file($file->getPathname())) {
                    $deleted++;
                }
            }
        }

        $out->line("Expired cache files deleted: {$deleted}.");

        return 0;
    }
}
