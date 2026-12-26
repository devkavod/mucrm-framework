<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;

/**
 * Turns the language files (PHP/JSON) into JavaScript files for the pages.
 *
 * The Vite plugin runs it (npm run dev / npm run build) through resources/js/lang.php.
 * The lang:build command does the same by hand; you do not need it day to day.
 *
 * Files it writes (inside public/build by default):
 *   lang/manifest.json               which file belongs to each language
 *   assets/lang/{locale}-{hash}.js   {hash} changes when the texts change, so the browser
 *                                    downloads the new file
 */
final class lang_compiler
{
    /** Default folder of the build: public/build. */
    public static function output_directory(): string
    {
        return kernel::base_path('public/build');
    }

    /** Folder of the manifest: {build}/lang. */
    public static function lang_directory(?string $buildDir = null): string
    {
        return ($buildDir ?? self::output_directory()) . DIRECTORY_SEPARATOR . 'lang';
    }

    /** Folder of the JavaScript files: {build}/assets/lang. */
    public static function assets_lang_directory(?string $buildDir = null): string
    {
        return ($buildDir ?? self::output_directory())
            . DIRECTORY_SEPARATOR . 'assets'
            . DIRECTORY_SEPARATOR . 'lang';
    }

    /** Path of the manifest, the list of generated files: {build}/lang/manifest.json. */
    public static function manifest_path(?string $buildDir = null): string
    {
        return self::lang_directory($buildDir) . DIRECTORY_SEPARATOR . 'manifest.json';
    }

    /**
     * Returns every language with all its texts: the framework's, with the app's on top.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function export_catalogs(): array
    {
        $tree = [];

        foreach (translator::available_locales() as $locale) {
            $tree[$locale] = translator::catalog($locale);
        }

        return $tree;
    }

    /** Same as export_catalogs(), as JSON text. Read by the Vite plugin. */
    public static function export_json(): string
    {
        return json_encode(
            self::export_catalogs(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Writes one JavaScript file per language and lang/manifest.json in the build folder.
     *
     * @return array{
     *     locales: list<string>,
     *     written: list<string>,
     *     skipped: list<string>,
     *     removed: list<string>,
     *     manifest: array<string, array{file: string, hash: string}>
     * }
     */
    public static function build(?string $buildDir = null): array
    {
        $buildDir = $buildDir ?? self::output_directory();
        $langDir  = self::lang_directory($buildDir);
        $assetDir = self::assets_lang_directory($buildDir);

        foreach ([$langDir, $assetDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Não foi possível criar {$dir}.");
            }
        }

        $locales  = translator::available_locales();
        $manifest = [];
        $written  = [];
        $skipped  = [];
        $keep     = [];

        foreach ($locales as $locale) {
            $catalog = translator::catalog($locale);
            $json    = json_encode(
                $catalog,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
            $hash     = substr(hash('sha256', $json), 0, 16);
            $fileName = "{$locale}-{$hash}.js";
            $relative = 'assets/lang/' . $fileName;
            $path     = $assetDir . DIRECTORY_SEPARATOR . $fileName;
            $body     = "export default {$json};\n";

            $keep[$fileName] = true;
            $manifest[$locale] = ['file' => $relative, 'hash' => $hash];

            if (is_file($path) && hash_file('sha256', $path) === hash('sha256', $body)) {
                $skipped[] = $locale;
                continue;
            }

            if (file_put_contents($path, $body) === false) {
                throw new \RuntimeException("Não foi possível gravar {$path}.");
            }

            $written[] = $locale;
        }

        $manifestJson = json_encode(
            $manifest,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        ) . "\n";

        if (file_put_contents(self::manifest_path($buildDir), $manifestJson) === false) {
            throw new \RuntimeException('Não foi possível gravar o manifest de idiomas.');
        }

        $removed = self::prune($assetDir, $keep);

        return [
            'locales'  => $locales,
            'written'  => $written,
            'skipped'  => $skipped,
            'removed'  => $removed,
            'manifest' => $manifest,
        ];
    }

    /**
     * Deletes the generated language files and the manifest.
     *
     * @param string|null $buildDir Build folder; null uses public/build.
     */
    public static function clear(?string $buildDir = null): bool
    {
        $buildDir = $buildDir ?? self::output_directory();
        $removed  = false;

        foreach ([self::assets_lang_directory($buildDir), self::lang_directory($buildDir)] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            self::remove_tree($dir);
            $removed = true;
        }

        // Older projects may have .js files directly in public/build/lang.
        $legacy = $buildDir . DIRECTORY_SEPARATOR . 'lang';
        if (is_dir($legacy)) {
            self::remove_tree($legacy);
            $removed = true;
        }

        return $removed;
    }

    /**
     * Deletes the .js files of old builds.
     *
     * @param array<string, true> $keep names of the files in assets/lang that stay
     * @return list<string>
     */
    private static function prune(string $dir, array $keep): array
    {
        $removed = [];

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || isset($keep[$entry])) {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $entry;

            if (is_file($path)) {
                unlink($path);
                $removed[] = $entry;
            }
        }

        return $removed;
    }

    private static function remove_tree(string $path): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() && !$item->isLink()
                ? rmdir($item->getPathname())
                : unlink($item->getPathname());
        }

        @rmdir($path);
        clearstatcache(true, $path);
    }
}
