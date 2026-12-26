<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;
use MUCRM\engine\template\view;

/**
 * Tells how the project's pages are made (the stack): php (default), vue, or react.
 *
 * It is set in config/system.php ('stack' => 'php'). When it is missing there, it is found by
 * the JavaScript file of the active theme (vue/app.js → vue, react/app.jsx → react). With no
 * such file, it is php.
 */
final class stack
{
    public const PHP = 'php';

    public const VUE = 'vue';

    public const REACT = 'react';

    public const ALL = [self::PHP, self::VUE, self::REACT];

    /** Main JavaScript files of each stack, in the order they are looked for in the theme. */
    public const ENTRIES = [
        self::VUE   => ['vue/app.js', 'vue/app.ts'],
        self::REACT => ['react/app.jsx', 'react/app.tsx', 'react/app.js'],
    ];

    /** Returns the stack: the one in system.stack, or the one found in the theme. */
    public static function current(): string
    {
        $configured = self::configured();

        if ($configured !== null) {
            return $configured;
        }

        $entry = self::entry_in(view::theme_stack());

        return $entry !== null ? $entry[0] : self::PHP;
    }

    /**
     * Returns system.stack, or null when it is not set.
     *
     * @throws \InvalidArgumentException Value is not php, vue, or react.
     */
    public static function configured(): ?string
    {
        // The config class and not the config() function, which the commands that run without
        // starting the framework do not have.
        $value = \MUCRM\engine\core\config::get('system.stack');

        if ($value === null || $value === '') {
            return null;
        }

        $value = strtolower(trim((string) $value));

        if (!in_array($value, self::ALL, true)) {
            throw new \InvalidArgumentException(
                "Stack inválida em config/system.php: [{$value}]. Use php, vue ou react."
            );
        }

        return $value;
    }

    /** Tells whether the project uses TypeScript for this stack (app.ts / app.tsx in the theme). */
    public static function typescript(string $stack, ?string $theme = null): bool
    {
        $entry = self::entry_in($theme !== null ? [$theme] : view::theme_stack(), $stack);

        return $entry !== null && preg_match('/\.tsx?$/', $entry[1]) === 1;
    }

    /** Returns the extension of the page files (.mucrm.php, .vue, .jsx, or .tsx). */
    public static function extension(string $stack, bool $typescript = false): string
    {
        return match ($stack) {
            self::VUE   => '.vue',
            self::REACT => $typescript ? '.tsx' : '.jsx',
            default     => '.mucrm.php',
        };
    }

    /**
     * Finds the first main JavaScript file that exists in these themes.
     *
     * @param list<string> $themes
     * @return array{0: string, 1: string}|null [stack, path relative to the root]
     */
    public static function entry_in(array $themes, ?string $only = null): ?array
    {
        foreach ($themes as $theme) {
            foreach (self::ENTRIES as $stack => $entries) {
                if ($only !== null && $only !== $stack) {
                    continue;
                }

                foreach ($entries as $entry) {
                    $relative = 'themes/' . $theme . '/' . $entry;

                    if (is_file(kernel::base_path($relative))) {
                        return [$stack, $relative];
                    }
                }
            }
        }

        return null;
    }
}
