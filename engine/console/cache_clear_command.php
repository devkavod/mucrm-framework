<?php

namespace MUCRM\engine\console;

/**
 * cache:clear — removes the view cache and the framework cache (including
 * namespace subfolders: storage/framework/cache/{namespace}/*.cache).
 *
 * It does not need the engine booted (it uses kernel::base_path(), which reads
 * MUCRM_BASE_PATH set by the project's autoload), so it still works when config is unavailable.
 * Redis keys (the redis driver) are not deleted here: they use TTL or redis-cli.
 */
final class cache_clear_command
{
    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        // kernel::base_path() uses MUCRM_BASE_PATH when set and, without it, MUCRM_ROOT/CWD.
        $base = rtrim(str_replace('\\', '/', \MUCRM\engine\core\kernel::base_path()), '/');

        foreach (glob($base . '/storage/cache/views/*.php') ?: [] as $file) {
            @unlink($file);
        }

        $frameworkCache = $base . '/storage/framework/cache';

        if (is_dir($frameworkCache)) {
            $this->clear_tree($frameworkCache);
        }

        $out->line('Cache cleared.');

        return 0;
    }

    /**
     * Deletes *.cache and *.php through the whole tree; removes empty namespace folders.
     * Keeps the storage/framework/cache root folder.
     */
    private function clear_tree(string $root): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $node) {
            $path = $node->getPathname();

            if ($node->isFile()) {
                $name = $node->getFilename();

                if (str_ends_with($name, '.cache') || str_ends_with($name, '.php')) {
                    @unlink($path);
                }

                continue;
            }

            if ($node->isDir() && realpath($path) !== realpath($root)) {
                @rmdir($path);
            }
        }
    }
}
