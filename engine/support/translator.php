<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;

/**
 * Finds the texts of the current language: the framework's own (validation, error pages) and
 * the app's, in lang/{locale}/. The app's text wins over the framework's.
 *
 * The text comes from the current language or, when missing there, from the fallback language.
 * A text may have a singular and a plural form (see choice()).
 *
 *   translator::get('validation.required', ['attribute' => 'E-mail']);
 *   __('errors.404.title');
 *   trans_choice('validation.items', 3);
 *   translator::available_locales();
 */
final class translator
{
    private static string $locale = 'pt_BR';

    private static string $fallback = 'pt_BR';

    private static bool $booted = false;

    /** @var array<string, array<string, mixed>> files already read, by "locale/file" */
    private static array $loaded = [];

    /**
     * Reads the current and fallback languages from system.locale and system.fallback_locale (default pt_BR).
     */
    public static function boot_from_config(): void
    {
        $locale = 'pt_BR';
        $fallback = 'pt_BR';

        if (function_exists('config')) {
            $configured = config('system.locale');
            if (is_string($configured) && $configured !== '') {
                $locale = $configured;
            }

            $configuredFallback = config('system.fallback_locale');
            if (is_string($configuredFallback) && $configuredFallback !== '') {
                $fallback = $configuredFallback;
            }
        }

        self::$locale   = self::is_valid_locale($locale) ? $locale : 'pt_BR';
        self::$fallback = self::is_valid_locale($fallback) ? $fallback : 'pt_BR';
        self::$loaded   = [];
        self::$booted   = true;

        if (request_context::active()) {
            request_context::set('locale', self::$locale);
        }
    }

    /**
     * Tells whether the language name has only letters, digits, '_' and '-'. It becomes a folder
     * name, so something like '../' cannot pass.
     */
    public static function is_valid_locale(string $locale): bool
    {
        return $locale !== '' && (bool) preg_match('/^[A-Za-z0-9_\-]+$/', $locale);
    }

    /** Changes the current language. An invalid name becomes pt_BR. */
    public static function set_locale(string $locale): void
    {
        if (!self::is_valid_locale($locale)) {
            $locale = 'pt_BR';
        }

        self::$locale = $locale;
        self::$booted = true;

        if (request_context::active()) {
            request_context::set('locale', self::$locale);
        }
    }

    /** Returns the current language. */
    public static function get_locale(): string
    {
        self::ensure_booted();

        return self::$locale;
    }

    /** Changes the fallback language, used when a text is missing in the current one. */
    public static function set_fallback(string $locale): void
    {
        self::$fallback = self::is_valid_locale($locale) ? $locale : 'pt_BR';
    }

    /** Returns the fallback language. */
    public static function get_fallback(): string
    {
        self::ensure_booted();

        return self::$fallback;
    }

    /**
     * Lists the languages that have a folder in engine/lang or in the app's lang/.
     *
     * @return list<string>
     */
    public static function available_locales(): array
    {
        $found = [];

        foreach (self::lang_roots() as $root) {
            if (!is_dir($root)) {
                continue;
            }

            foreach (scandir($root) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || !self::is_valid_locale($entry)) {
                    continue;
                }

                $path = $root . DIRECTORY_SEPARATOR . $entry;

                if (is_dir($path)) {
                    $found[$entry] = true;
                }
            }
        }

        $locales = array_keys($found);
        sort($locales);

        return $locales;
    }

    /**
     * Lists the translation files of a language, without the extension: 'validation', 'errors'...
     * Both the framework's and the app's.
     *
     * @return list<string>
     */
    public static function groups_for(string $locale): array
    {
        if (!self::is_valid_locale($locale)) {
            return [];
        }

        $groups = [];

        foreach (self::lang_roots() as $root) {
            $dir = $root . DIRECTORY_SEPARATOR . $locale;

            if (!is_dir($dir)) {
                continue;
            }

            foreach (scandir($dir) ?: [] as $file) {
                if (!preg_match('/^([A-Za-z0-9_\-]+)\.(php|json)$/', $file, $m)) {
                    continue;
                }

                $groups[$m[1]] = true;
            }
        }

        $names = array_keys($groups);
        sort($names);

        return $names;
    }

    /**
     * Returns all the texts of a language: file name => texts.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function catalog(string $locale): array
    {
        self::ensure_booted();

        if (!self::is_valid_locale($locale)) {
            return [];
        }

        $tree = [];

        foreach (self::groups_for($locale) as $group) {
            $tree[$group] = self::load_group($locale, $group);
        }

        return $tree;
    }

    /**
     * Returns the text of a key ('file.name'). When it is missing, tries the fallback language;
     * when it is missing there too, returns the key itself.
     *
     * @param array<string, scalar|null> $replace name => value put in place of :name in the text
     */
    public static function get(string $key, array $replace = [], ?string $locale = null): string
    {
        self::ensure_booted();

        $line = self::line($key, $locale ?? self::$locale);

        if ($line === null && ($locale ?? self::$locale) !== self::$fallback) {
            $line = self::line($key, self::$fallback);
        }

        if ($line === null) {
            return self::make_replacements($key, $replace);
        }

        return self::make_replacements($line, $replace);
    }

    /**
     * Returns the singular or plural form of a text, according to the number. :count in the text
     * becomes the number.
     *
     * Format: `{0} none|{1} one|[2,*] :count items` or `one|:count items`.
     *
     * @param array<string, scalar|null> $replace name => value put in place of :name in the text
     */
    public static function choice(string $key, int|float $number, array $replace = [], ?string $locale = null): string
    {
        self::ensure_booted();

        $line = self::line($key, $locale ?? self::$locale);

        if ($line === null && ($locale ?? self::$locale) !== self::$fallback) {
            $line = self::line($key, self::$fallback);
        }

        if ($line === null) {
            $line = $key;
        }

        $segment = self::choose($line, $number);
        $replace = array_merge(['count' => $number], $replace);

        return self::make_replacements($segment, $replace);
    }

    /** Tells whether the key has a text, in this language or in the fallback one. */
    public static function has(string $key, ?string $locale = null): bool
    {
        self::ensure_booted();

        if (self::line($key, $locale ?? self::$locale) !== null) {
            return true;
        }

        if (($locale ?? self::$locale) === self::$fallback) {
            return false;
        }

        return self::line($key, self::$fallback) !== null;
    }

    /** Forgets the files already read (tests / lang:clear). */
    public static function flush(): void
    {
        self::$loaded = [];
        self::$booted = false;
        self::$locale = 'pt_BR';
        self::$fallback = 'pt_BR';
    }

    private static function ensure_booted(): void
    {
        if (!self::$booted) {
            self::boot_from_config();
        }
    }

    /**
     * Returns the language folders: the framework's and the app's.
     *
     * @return list<string>
     */
    public static function lang_roots(): array
    {
        $roots = [
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lang',
        ];

        try {
            if (class_exists(kernel::class, false) || class_exists(kernel::class)) {
                $roots[] = kernel::base_path('lang');
            } elseif (function_exists('base_path')) {
                $roots[] = base_path('lang');
            }
        } catch (\Throwable) {
            // The project folder is not known yet: use only the framework's texts.
        }

        return $roots;
    }

    private static function line(string $key, string $locale): ?string
    {
        if (!self::is_valid_locale($locale)) {
            return null;
        }

        $parts = explode('.', $key, 2);

        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        [$group, $item] = $parts;

        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $group)) {
            return null;
        }

        $lines = self::load_group($locale, $group);
        $value = self::data_get($lines, $item);

        return is_string($value) ? $value : null;
    }

    /**
     * Reads one translation file of a language and joins the framework's texts with the app's.
     *
     * @return array<string, mixed>
     */
    private static function load_group(string $locale, string $group): array
    {
        $cacheKey = $locale . '/' . $group;

        if (isset(self::$loaded[$cacheKey])) {
            return self::$loaded[$cacheKey];
        }

        $merged = [];

        foreach (self::group_sources($locale, $group) as $source) {
            $data = self::read_source($source);

            if (is_array($data)) {
                $merged = array_replace_recursive($merged, $data);
            }
        }

        self::$loaded[$cacheKey] = $merged;

        return $merged;
    }

    /**
     * Lists the files to read, in order: the framework's, then the app's; in each one, .php and
     * then .json. The last one wins.
     *
     * @return list<array{path: string, type: string}>
     */
    private static function group_sources(string $locale, string $group): array
    {
        $sources = [];

        foreach (self::lang_roots() as $root) {
            $base = $root . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . $group;

            foreach (['php', 'json'] as $type) {
                $path = $base . '.' . $type;

                if (is_file($path)) {
                    $sources[] = ['path' => $path, 'type' => $type];
                }
            }
        }

        return $sources;
    }

    /**
     * Reads one file; null when it does not have a list of texts.
     *
     * @param array{path: string, type: string} $source
     * @return array<string, mixed>|null
     */
    private static function read_source(array $source): ?array
    {
        if ($source['type'] === 'php') {
            /** @var mixed $data */
            $data = require $source['path'];

            return is_array($data) ? $data : null;
        }

        $raw = @file_get_contents($source['path']);

        if ($raw === false || $raw === '') {
            return null;
        }

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Reads a value from nested arrays by a key with dots.
     *
     * @param array<string, mixed> $data
     */
    private static function data_get(array $data, string $key): mixed
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        $segments = explode('.', $key);
        $cursor   = $data;

        foreach ($segments as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return null;
            }

            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /**
     * Puts the values in place of :name in the text.
     *
     * @param array<string, scalar|null> $replace
     */
    private static function make_replacements(string $line, array $replace): string
    {
        if ($replace === []) {
            return $line;
        }

        $pairs = [];

        foreach ($replace as $key => $value) {
            $pairs[':' . $key] = (string) ($value ?? '');
        }

        // strtr() replaces the longest names first, so :values is not taken as :value + "s".
        return strtr($line, $pairs);
    }

    private static function choose(string $line, int|float $number): string
    {
        $segments = explode('|', $line);

        if (count($segments) === 1) {
            return $line;
        }

        foreach ($segments as $segment) {
            $segment = trim($segment);

            if (preg_match('/^\{(-?\d+)\}\s*(.*)$/s', $segment, $m)) {
                if ((float) $m[1] === (float) $number) {
                    return $m[2];
                }

                continue;
            }

            if (preg_match('/^\[([^\]]+)\]\s*(.*)$/s', $segment, $m)) {
                if (self::in_range($number, $m[1])) {
                    return $m[2];
                }

                continue;
            }
        }

        // Without {0} or [2,*]: the first form is for 1, and the second for any other number, zero included.
        $index = ((int) $number === 1) ? 0 : min(1, count($segments) - 1);
        $plain = [];

        foreach ($segments as $segment) {
            $segment = trim($segment);

            if (preg_match('/^\{|^\[/', $segment)) {
                continue;
            }

            $plain[] = $segment;
        }

        if ($plain === []) {
            return trim($segments[min($index, count($segments) - 1)]);
        }

        return $plain[min($index, count($plain) - 1)];
    }

    private static function in_range(int|float $number, string $range): bool
    {
        $parts = explode(',', $range, 2);
        $from  = trim($parts[0]);
        $to    = isset($parts[1]) ? trim($parts[1]) : $from;

        $min = $from === '*' ? -INF : (float) $from;
        $max = $to === '*' ? INF : (float) $to;

        return $number >= $min && $number <= $max;
    }
}
