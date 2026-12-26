<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * assets:publish — copies the images, CSS, and JavaScript of themes and modules into public/.
 *
 *   php mucrm assets:publish
 *
 *   themes/{theme}/assets                → public/themes/{theme}/assets
 *   app/modules/{module}/views/assets    → public/modules/{module}/assets
 *
 * The URLs stay the same (/themes/{theme}/assets/..., /modules/{module}/assets/...): with the
 * copy in public/, the web server serves the file directly, without going through PHP. Without the
 * copy, PHP sends the file (asset_server). Use it on deploy; during development you don't
 * need it (and a forgotten copy hides your changes: assets:clear deletes it).
 *
 * Every run deletes and creates public/themes and public/modules again, so a file that
 * was deleted from the theme or the module is deleted there too.
 */
final class assets_publish_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Usage: php mucrm assets:publish');

            return 1;
        }

        assets_clear_command::remove_published();

        $copied = 0;

        foreach (self::sources() as $source => $target) {
            $copied += self::copy_directory($source, $target);
            $out->line('  ' . self::relative($source) . ' → ' . self::relative($target));
        }

        $out->line("Assets published: {$copied} files in public/themes and public/modules.");

        return 0;
    }

    /**
     * Lists the asset folders that exist and where each one goes in public/.
     *
     * @return array<string, string> source => destination
     */
    public static function sources(): array
    {
        $map = [];

        foreach (glob(kernel::base_path('themes/*/assets'), GLOB_ONLYDIR) ?: [] as $folder) {
            $theme = basename(dirname($folder));

            if (preg_match('/^[A-Za-z0-9_\-]+$/', $theme)) {
                $map[$folder] = kernel::base_path('public/themes/' . $theme . '/assets');
            }
        }

        foreach (glob(kernel::base_path('app/modules/*/views/assets'), GLOB_ONLYDIR) ?: [] as $folder) {
            $module = basename(dirname($folder, 2));

            if (preg_match('/^[A-Za-z0-9_]+$/', $module)) {
                $map[$folder] = kernel::base_path('public/modules/' . $module . '/assets');
            }
        }

        return $map;
    }

    /** Copies a folder, only the files with an extension the asset_server also sends. */
    private static function copy_directory(string $source, string $target): int
    {
        $count = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($items as $item) {
            if (!$item->isFile() || \MUCRM\engine\foundation\asset_server::type($item->getPathname()) === 'application/octet-stream') {
                continue;
            }

            $destination = $target . '/' . str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));

            if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0775, true) && !is_dir(dirname($destination))) {
                throw new \RuntimeException('could not create ' . self::relative(dirname($destination)));
            }

            if (!copy($item->getPathname(), $destination)) {
                throw new \RuntimeException('could not copy ' . self::relative($item->getPathname()));
            }

            $count++;
        }

        return $count;
    }

    private static function relative(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', kernel::base_path()), '/') . '/';

        return str_replace($base, '', str_replace('\\', '/', $path));
    }
}
