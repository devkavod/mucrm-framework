<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;

/**
 * Compiles PHP/JSON language catalogs into ESM bundles for the frontend.
 *
 * Used by the Vite plugin (npm run dev / npm run build) via resources/js/lang.php.
 * The CLI `lang:build` remains optional for debugging — not required in the workflow.
 *
 * Output layout (under public/build by default):
 *   lang/manifest.json
 *   assets/lang/{locale}-{hash}.js
 */
final class lang_compiler
{
    public static function output_directory(): string
    {
        return kernel::base_path('public/build');
    }

    public static function lang_directory(?string $buildDir = null): string
    {
        return ($buildDir ?? self::output_directory()) . DIRECTORY_SEPARATOR . 'lang';
    }

    public static function assets_lang_directory(?string $buildDir = null): string
    {
        return ($buildDir ?? self::output_directory())
            . DIRECTORY_SEPARATOR . 'assets'
            . DIRECTORY_SEPARATOR . 'lang';
    }

    public static function manifest_path(?string $buildDir = null): string
    {
        return self::lang_directory($buildDir) . DIRECTORY_SEPARATOR . 'manifest.json';
    }

    /**
     * All discovered locales → merged catalogs (engine + app, PHP + JSON).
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

    /** JSON object of export_catalogs() (UTF-8, for the Vite lang.php bridge). */
    public static function export_json(): string
    {
        return json_encode(
            self::export_catalogs(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Writes hashed ESM bundles + lang/manifest.json under the build directory.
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
     * Removes lang bundles + manifest under public/build (or a custom build dir).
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

        // Legacy path from earlier 3.44 layout: public/build/lang/*.js at the root of lang/
        $legacy = $buildDir . DIRECTORY_SEPARATOR . 'lang';
        if (is_dir($legacy)) {
            self::remove_tree($legacy);
            $removed = true;
        }

        return $removed;
    }

    /**
     * @param array<string, true> $keep basenames in assets/lang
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
