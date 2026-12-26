<?php

namespace MUCRM\engine\console;

use MUCRM\engine\support\lang_compiler;
use MUCRM\engine\support\translator;

/**
 * lang:clear — deletes the language files made for JavaScript (public/build/lang and
 * public/build/assets/lang) and forgets the texts already loaded.
 *
 *   php mucrm lang:clear
 */
final class lang_clear_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Usage: php mucrm lang:clear');

            return 1;
        }

        $removed = lang_compiler::clear();
        translator::flush();

        $out->line($removed
            ? 'Language bundles deleted (public/build/lang and assets/lang) and the translator cache cleared.'
            : 'Nothing to delete in the language bundles; translator cache cleared.');

        return 0;
    }
}
