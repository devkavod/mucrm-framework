<?php

namespace MUCRM\engine\console;

use MUCRM\engine\cache\file_cache;

/**
 * cache:clear — deletes the compiled views and the framework cache (including
 * the subfolders: storage/framework/cache/{namespace}/*.cache).
 *
 * Data that exists only in the cache stays until it expires: job batches in progress, the scheduler
 * lock, the saved answers that stop a repeated request from running twice (idempotency), and the
 * metrics. Deleting them in a deploy could lose the count of a batch or charge a customer twice.
 * --all deletes them too.
 *
 * It does not start the framework (it uses kernel::base_path(), which reads
 * MUCRM_BASE_PATH set by the project's autoload), so it works even with an error in config/.
 * With the redis driver, the keys are not deleted here: they expire by themselves, or use redis-cli.
 */
final class cache_clear_command
{
    /** Cache folders with data that exists nowhere else. */
    private const KEPT = ['queue_batch', 'scheduler', 'idempotency', 'metrics', 'flags'];

    /**
     * Runs the command.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        $unknown = array_values(array_diff(array_slice($argv, 2), ['--all']));

        if ($unknown !== []) {
            $out->error('ERROR: unknown option: ' . implode(' ', $unknown));
            $out->error('Usage: php mucrm cache:clear [--all]');

            return 1;
        }

        // Project root: MUCRM_BASE_PATH when it is set; otherwise MUCRM_ROOT or the current folder.
        $base = rtrim(str_replace('\\', '/', \MUCRM\engine\core\kernel::base_path()), '/');

        foreach (glob($base . '/storage/cache/views/*.php') ?: [] as $file) {
            @unlink($file);
        }

        $frameworkCache = $base . '/storage/framework/cache';

        if (is_dir($frameworkCache)) {
            $kept = $this->clear_tree($frameworkCache, in_array('--all', $argv, true) ? [] : self::KEPT);
        }

        $out->line('Cache cleared.');

        if (!empty($kept)) {
            $out->line("Kept: {$kept} file(s) of batches, scheduler, idempotency, metrics and flags still in use (--all deletes them too).");
        }

        return 0;
    }

    /**
     * Deletes *.cache and *.php in the folder and its subfolders, and the subfolders left empty.
     * The storage/framework/cache folder itself stays.
     *
     * @param list<string> $keptNamespaces Folders where a file that has not expired stays.
     * @return int Files that stayed.
     */
    private function clear_tree(string $root, array $keptNamespaces): int
    {
        $kept = 0;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $node) {
            $path = $node->getPathname();

            if ($node->isFile()) {
                $name = $node->getFilename();

                if (in_array(basename($node->getPath()), $keptNamespaces, true) && str_ends_with($name, '.cache')) {
                    // Checks and deletes with the file locked, so a value written right now is not lost.
                    if (!file_cache::delete_expired_file($path, 0) && file_cache::is_live_file($path)) {
                        $kept++;
                    }

                    continue;
                }

                if (str_ends_with($name, '.cache') || str_ends_with($name, '.php')) {
                    @unlink($path);
                }

                continue;
            }

            if ($node->isDir() && realpath($path) !== realpath($root)) {
                @rmdir($path);
            }
        }

        return $kept;
    }
}
