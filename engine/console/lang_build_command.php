<?php

namespace MUCRM\engine\console;

use MUCRM\engine\support\lang_compiler;

/**
 * lang:build — turns the language files (lang/) into JavaScript files for the pages.
 *
 * You rarely need it: npm run dev and npm run build already do it.
 *
 *   php mucrm lang:build
 */
final class lang_build_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Usage: php mucrm lang:build');

            return 1;
        }

        try {
            $result = lang_compiler::build();
        } catch (\Throwable $e) {
            $out->error('ERROR: ' . $e->getMessage());

            return 1;
        }

        foreach ($result['written'] as $locale) {
            $entry = $result['manifest'][$locale];
            $out->line("compiled: {$locale} → {$entry['file']}");
        }

        foreach ($result['skipped'] as $locale) {
            $entry = $result['manifest'][$locale];
            $out->line("unchanged: {$locale} → {$entry['file']}");
        }

        foreach ($result['removed'] as $file) {
            $out->line("removed: {$file}");
        }

        $total = count($result['locales']);
        $out->line();
        $out->line($total === 0
            ? 'No locale to compile.'
            : "{$total} locale(s) · " . count($result['written']) . ' written · '
                . count($result['skipped']) . ' unchanged.');

        return 0;
    }
}
