<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * assets:clear — apaga as cópias feitas pelo assets:publish (public/themes e public/modules).
 *
 *   php mucrm assets:clear
 *
 * Depois disso os assets de temas e módulos voltam a ser entregues pelo asset_server,
 * direto das pastas originais (o normal durante o desenvolvimento).
 */
final class assets_clear_command
{
    /** Pastas geradas pelo assets:publish. */
    private const PUBLISHED = ['public/themes', 'public/modules'];

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Uso: php mucrm assets:clear');

            return 1;
        }

        self::remove_published();
        $out->line('assets publicados apagados (public/themes e public/modules).');

        return 0;
    }

    /** Apaga public/themes e public/modules, se existirem. */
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
