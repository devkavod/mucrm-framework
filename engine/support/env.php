<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;

/**
 * Variables from the project-root .env file, read by the env() helper:
 *
 *   // config/system.php
 *   'host'     => env('DB_HOST', '127.0.0.1'),
 *   'password' => env('DB_PASSWORD', ''),
 *
 * The .env stays out of Git: each machine has its own, with whatever changes from
 * one place to another (database, passwords, debug). On a release deploy it is a
 * shared file, so a new release already comes up with the database configured.
 *
 * A variable already set in the server environment (panel, Docker, export) wins
 * over the one in .env.
 *
 * Format, one variable per line:
 *
 *   # comment
 *   DB_HOST=127.0.0.1
 *   DB_PASSWORD="password with spaces and # in the middle"
 *   APP_NAME='My Store'
 *   export MAIL_PORT=587
 *
 * true, false, null, and empty (with or without parentheses) become true, false, null, and ''.
 *
 * In tests (APP_ENV=testing in phpunit.xml), .env.testing is read on top of .env:
 * it only needs what changes, such as the test database (DB_DATABASE=loja_test).
 */
final class env
{
    /** @var array<string, string>|null Values read from .env (null: not read yet). */
    private static ?array $values = null;

    /**
     * Returns the variable's value, or $default when it does not exist.
     *
     * The .env is read on the first call, from the project root.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::from_server($key);

        if ($value === null) {
            if (self::$values === null) {
                self::load(kernel::base_path());
            }

            $value = self::$values[$key] ?? null;
        }

        return $value === null ? $default : self::cast($value);
    }

    /**
     * Reads the .env from the given folder (the project root). With no file, nothing is set.
     */
    public static function load(string $basePath): void
    {
        self::$values = [];

        if ($basePath === '') {
            return;
        }

        foreach (self::files($basePath) as $file) {
            if (is_file($file)) {
                self::$values = array_merge(self::$values, self::parse((string) file_get_contents($file)));
            }
        }
    }

    /**
     * Returns the files to read, in order: .env and, in tests, .env.testing.
     *
     * @return list<string>
     */
    public static function files(string $basePath): array
    {
        $base  = rtrim(str_replace('\\', '/', $basePath), '/');
        $files = [$base . '/.env'];

        if (self::testing()) {
            $files[] = $base . '/.env.testing';
        }

        return $files;
    }

    /** Tells whether this is a test run: APP_ENV=testing, set by phpunit.xml. */
    public static function testing(): bool
    {
        return self::from_server('APP_ENV') === 'testing';
    }

    /** Forgets what was read: the next env() call reads .env again. */
    public static function reset(): void
    {
        self::$values = null;
    }

    /**
     * Turns the contents of a .env into [name => value]. Lines that do not follow
     * the NAME=value format are ignored.
     *
     * @return array<string, string>
     */
    public static function parse(string $content): array
    {
        $values = [];

        // Windows Notepad may save the file with an invisible mark (BOM) at the start.
        if (str_starts_with($content, "\u{FEFF}")) {
            $content = substr($content, strlen("\u{FEFF}"));
        }

        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }

            $equals = strpos($line, '=');

            if ($equals === false) {
                continue;
            }

            $name = trim(substr($line, 0, $equals));

            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $name)) {
                continue;
            }

            $values[$name] = self::value(substr($line, $equals + 1));
        }

        return $values;
    }

    /**
     * Reads the value after "=":
     *   "double quoted"  accepts \n, \t, \" and \\
     *   'single quoted'  stays exactly as written
     *   unquoted         ends where a " # comment" starts (DB_PASSWORD= # none is '')
     */
    private static function value(string $raw): string
    {
        if (preg_match('/^\s+#/', $raw) === 1) {
            return '';
        }

        $raw = trim($raw);

        if ($raw === '') {
            return '';
        }

        $quote = $raw[0];

        if ($quote === "'") {
            $end = strpos($raw, "'", 1);

            return $end === false ? substr($raw, 1) : substr($raw, 1, $end - 1);
        }

        if ($quote === '"') {
            // Up to the closing quote; a quote written as \" does not close it.
            preg_match('/^"((?:[^"\\\\]|\\\\.)*)"?/s', $raw, $match);

            return strtr($match[1] ?? '', ['\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\"' => '"', '\\\\' => '\\']);
        }

        $comment = strpos($raw, ' #');

        return $comment === false ? $raw : rtrim(substr($raw, 0, $comment));
    }

    /** Server environment variable, when it exists. */
    private static function from_server(string $key): ?string
    {
        $value = getenv($key);

        if (is_string($value)) {
            return $value;
        }

        return isset($_ENV[$key]) && is_string($_ENV[$key]) ? $_ENV[$key] : null;
    }

    /** true, false, null, and empty written in .env become the PHP values. */
    private static function cast(string $value): mixed
    {
        return match (strtolower($value)) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'null', '(null)'   => null,
            'empty', '(empty)' => '',
            default            => $value,
        };
    }
}
