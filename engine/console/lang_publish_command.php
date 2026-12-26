<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\support\translator;

/**
 * lang:publish — copies the framework's language files to the project's lang/{locale}/, so you can
 * change the texts. A file that already exists stays, unless you use --force.
 *
 *   php mucrm lang:publish
 *   php mucrm lang:publish pt_BR
 *   php mucrm lang:publish en --force
 */
final class lang_publish_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        $force = false;
        $locale = null;

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '--force') {
                $force = true;
                continue;
            }

            if (str_starts_with($arg, '-')) {
                $out->error("ERROR: unknown option: {$arg}");
                $out->error('Usage: php mucrm lang:publish [locale] [--force]');

                return 1;
            }

            if ($locale !== null) {
                $out->error('Usage: php mucrm lang:publish [locale] [--force]');

                return 1;
            }

            $locale = $arg;
        }

        $stubsRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'lang';

        if (!is_dir($stubsRoot)) {
            $out->error('ERROR: stubs/lang folder not found in the framework.');

            return 1;
        }

        $locales = $locale === null
            ? array_values(array_filter(
                scandir($stubsRoot) ?: [],
                static fn (string $entry): bool => $entry !== '.' && $entry !== '..'
                    && translator::is_valid_locale($entry)
                    && is_dir($stubsRoot . DIRECTORY_SEPARATOR . $entry)
            ))
            : [$locale];

        if ($locale !== null && !translator::is_valid_locale($locale)) {
            $out->error("ERROR: invalid locale: {$locale}");

            return 1;
        }

        sort($locales);
        $copied = 0;
        $skipped = 0;

        foreach ($locales as $name) {
            $from = $stubsRoot . DIRECTORY_SEPARATOR . $name;

            if (!is_dir($from)) {
                $out->error("ERROR: stub not found for {$name}.");

                return 1;
            }

            $to = kernel::base_path('lang/' . $name);

            if (!is_dir($to) && !mkdir($to, 0775, true) && !is_dir($to)) {
                $out->error("ERROR: could not create lang/{$name}.");

                return 1;
            }

            foreach (scandir($from) ?: [] as $file) {
                if (!str_ends_with($file, '.php')) {
                    continue;
                }

                $source = $from . DIRECTORY_SEPARATOR . $file;
                $target = $to . DIRECTORY_SEPARATOR . $file;

                $exists = is_file($target);

                if ($exists && !$force) {
                    $out->line("skipped: lang/{$name}/{$file} (already exists; use --force)");
                    $skipped++;
                    continue;
                }

                if (!copy($source, $target)) {
                    $out->error("ERROR: failed to copy lang/{$name}/{$file}.");

                    return 1;
                }

                $out->line(($exists ? 'updated' : 'created') . ": lang/{$name}/{$file}");
                $copied++;
            }
        }

        $out->line();
        $out->line("{$copied} file(s) published" . ($skipped > 0 ? ", {$skipped} skipped." : '.'));

        return 0;
    }
}
