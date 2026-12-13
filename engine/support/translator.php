<?php

namespace MUCRM\engine\support;

/**
 * Catálogo de frases do motor: validação, páginas de erro e o que o app
 * publicar em lang/{locale}/. Idioma ativo, fallback e plural.
 *
 *   translator::get('validation.required', ['attribute' => 'E-mail']);
 *   __('errors.404.title');
 *   trans_choice('validation.items', 3);
 */
final class translator
{
    private static string $locale = 'pt_BR';

    private static string $fallback = 'pt_BR';

    private static bool $booted = false;

    /** @var array<string, array<string, mixed>> group → linhas, por "locale/group" */
    private static array $loaded = [];

    /** Lê system.locale / system.fallback_locale (padrão pt_BR). */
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

        self::$locale   = $locale;
        self::$fallback = $fallback;
        self::$loaded   = [];
        self::$booted   = true;

        if (request_context::active()) {
            request_context::set('locale', self::$locale);
        }
    }

    public static function set_locale(string $locale): void
    {
        self::$locale = $locale !== '' ? $locale : 'pt_BR';
        self::$booted = true;

        if (request_context::active()) {
            request_context::set('locale', self::$locale);
        }
    }

    public static function get_locale(): string
    {
        self::ensure_booted();

        return self::$locale;
    }

    public static function set_fallback(string $locale): void
    {
        self::$fallback = $locale !== '' ? $locale : 'pt_BR';
    }

    public static function get_fallback(): string
    {
        self::ensure_booted();

        return self::$fallback;
    }

    /**
     * Traduz a chave. Se faltar no idioma ativo, tenta o fallback.
     * Sem linha nos dois, devolve a própria chave.
     *
     * @param array<string, scalar|null> $replace Pares :nome → valor.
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
     * Escolhe o segmento de plural da linha e aplica :count / replacements.
     *
     * Formato: `{0} nenhum|{1} um|[2,*] :count itens` ou `um|:count itens`.
     *
     * @param array<string, scalar|null> $replace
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

    /** Limpa o cache de catálogos (testes). */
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

    private static function line(string $key, string $locale): ?string
    {
        $parts = explode('.', $key, 2);

        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        [$group, $item] = $parts;
        $lines          = self::load_group($locale, $group);
        $value          = self::data_get($lines, $item);

        return is_string($value) ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function load_group(string $locale, string $group): array
    {
        $cacheKey = $locale . '/' . $group;

        if (isset(self::$loaded[$cacheKey])) {
            return self::$loaded[$cacheKey];
        }

        $merged = [];

        foreach (self::group_paths($locale, $group) as $path) {
            if (!is_file($path)) {
                continue;
            }

            /** @var mixed $data */
            $data = require $path;

            if (is_array($data)) {
                $merged = array_replace_recursive($merged, $data);
            }
        }

        self::$loaded[$cacheKey] = $merged;

        return $merged;
    }

    /**
     * App (lang/) sobrescreve o engine (engine/lang/).
     *
     * @return list<string>
     */
    private static function group_paths(string $locale, string $group): array
    {
        $paths = [
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lang' . DIRECTORY_SEPARATOR
            . $locale . DIRECTORY_SEPARATOR . $group . '.php',
        ];

        if (function_exists('base_path')) {
            try {
                $paths[] = base_path(
                    'lang' . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . $group . '.php'
                );
            } catch (\Throwable) {
                // Sem kernel / base_path ainda.
            }
        }

        return $paths;
    }

    /**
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

        // strtr troca o marcador mais longo primeiro (:values antes de :value) e
        // não substitui de novo o texto que já entrou.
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

        // Sem intervalo: índice 0 = singular (1), 1 = plural (resto). Número 0 usa plural.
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
