<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * assets:clear — deletes the copies made by assets:publish (public/themes and public/modules).
 *
 *   php mucrm assets:clear
 *
 * After that, the files of themes and modules are sent by PHP again (asset_server),
 * straight from the original folders (the usual setup during development).
 */
final class assets_clear_command
{
    /** Folders created by assets:publish. */
    private const PUBLISHED = ['public/themes', 'public/modules'];

    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Usage: php mucrm assets:clear');

            return 1;
        }

        self::remove_published();
        $out->line('Published assets deleted (public/themes and public/modules).');

        return 0;
    }

    /** Deletes public/themes and public/modules, if they exist. */
    public static function remove_published(): void
    {
        foreach (self::PUBLISHED as $folder) {
            $path = kernel::base_path($folder);

            if (is_dir($path)) {
                self::remove_directory($path);
            }
        }
    }

    private static function remove_directory(string $path): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
