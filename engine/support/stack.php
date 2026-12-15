<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;
use MUCRM\engine\template\view;

/**
 * View stack of the project: php (default), vue, or react.
 *
 * Set in config/system.php ('stack' => 'php'). Without the key — projects from
 * before 2.3 — the stack is inferred from the active theme's JavaScript entry
 * (vue/app.js → vue, react/app.jsx → react). With no entry, it is php.
 */
final class stack
{
    public const PHP = 'php';

    public const VUE = 'vue';

    public const REACT = 'react';

    public const ALL = [self::PHP, self::VUE, self::REACT];

    /** JavaScript entries for each stack, in the order searched in the theme. */
    public const ENTRIES = [
        self::VUE   => ['vue/app.js', 'vue/app.ts'],
        self::REACT => ['react/app.jsx', 'react/app.tsx', 'react/app.js'],
    ];

    /** Configured stack (system.stack), or the one inferred from the theme. */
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
     * Value of system.stack, or null when the key is missing.
     *
     * @throws \InvalidArgumentException Value is not php, vue, or react.
     */
    public static function configured(): ?string
    {
        $value = function_exists('config') ? config('system.stack') : null;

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

    /** Whether the project uses TypeScript for this stack (app.ts / app.tsx in the theme). */
    public static function typescript(string $stack, ?string $theme = null): bool
    {
        $entry = self::entry_in($theme !== null ? [$theme] : view::theme_stack(), $stack);

        return $entry !== null && preg_match('/\.tsx?$/', $entry[1]) === 1;
    }

    /** View file extension for the stack (.mucrm.php, .vue, .jsx, or .tsx). */
    public static function extension(string $stack, bool $typescript = false): string
    {
        return match ($stack) {
            self::VUE   => '.vue',
            self::REACT => $typescript ? '.tsx' : '.jsx',
            default     => '.mucrm.php',
        };
    }

    /**
     * First JavaScript entry that exists in the given themes.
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
