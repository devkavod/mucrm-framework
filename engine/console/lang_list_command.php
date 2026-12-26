<?php

namespace MUCRM\engine\console;

use MUCRM\engine\support\translator;

/**
 * lang:list — lists the languages found in engine/lang and in the project's lang/.
 *
 *   php mucrm lang:list
 */
final class lang_list_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Usage: php mucrm lang:list');

            return 1;
        }

        $locales = translator::available_locales();

        if ($locales === []) {
            $out->line('No locale found.');

            return 0;
        }

        $active   = translator::get_locale();
        $fallback = translator::get_fallback();

        foreach ($locales as $locale) {
            $groups = translator::groups_for($locale);
            $mark   = [];

            if ($locale === $active) {
                $mark[] = 'active';
            }

            if ($locale === $fallback) {
                $mark[] = 'fallback';
            }

            $suffix = $mark === [] ? '' : ' (' . implode(', ', $mark) . ')';
            $count  = count($groups);
            $out->line("{$locale}{$suffix} — {$count} " . ($count === 1 ? 'group' : 'groups'));
        }

        $out->line();
        $out->line(count($locales) === 1 ? '1 locale.' : count($locales) . ' locales.');

        return 0;
    }
}
