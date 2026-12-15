<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * Helpers shared by the make:* commands.
 */
final class scaffolding
{
    /**
     * UserData / user-data / user_data → user_data
     */
    public static function snake(string $name): string
    {
        $name = trim(str_replace(['\\', '/', '-'], ['_', '_', '_'], $name));
        $name = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name) ?? $name;
        $name = strtolower($name);
        $name = preg_replace('/_+/', '_', $name) ?? $name;

        return trim($name, '_');
    }

    /**
     * Ensures the suffix (_handler, _job, _data...).
     */
    public static function ensure_suffix(string $snake, string $suffix): string
    {
        $suffix = ltrim($suffix, '_');

        if ($snake === '' || str_ends_with($snake, '_' . $suffix) || $snake === $suffix) {
            return $snake;
        }

        return $snake . '_' . $suffix;
    }

    /**
     * Simple plural for a table name.
     */
    public static function pluralize(string $snake): string
    {
        if ($snake === '') {
            return $snake;
        }

        if (str_ends_with($snake, 's')) {
            return $snake;
        }

        if (str_ends_with($snake, 'y') && !preg_match('/[aeiou]y$/i', $snake)) {
            return substr($snake, 0, -1) . 'ies';
        }

        return $snake . 's';
    }

    /**
     * Validates a snake_case identifier (only a-z, 0-9, _).
     */
    public static function assert_identifier(string $name, string $label = 'name'): void
    {
        if ($name === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException(
                "Invalid {$label}: use lowercase letters, numbers and underscore (e.g. user_data)."
            );
        }
    }

    /**
     * Normalizes a relative path (no .. / absolute).
     *
     * @return list<string>
     */
    public static function path_segments(string $path): array
    {
        $path = str_replace('\\', '/', trim($path));
        $path = trim($path, '/');

        if ($path === '') {
            return [];
        }

        $parts = [];

        foreach (explode('/', $path) as $part) {
            $part = trim($part);

            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..' || str_contains($part, ':')) {
                throw new \InvalidArgumentException('Invalid path.');
            }

            $parts[] = self::snake($part);
        }

        return $parts;
    }

    /**
     * UserProfile / user_profile / user-profile / userProfile → UserProfile
     * (a Vue/React component name).
     */
    public static function pascal(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', self::snake($name))));
    }

    /**
     * Splits a name with a path: Admin/UserProfile → [['admin'], 'UserProfile'].
     * Folders come out in snake_case; the final name comes back as typed, so the
     * caller can convert it (snake_case in PHP, PascalCase in Vue/React).
     *
     * @return array{0: list<string>, 1: string}
     */
    public static function split_name(string $name, string $label = 'Name'): array
    {
        $name = trim(str_replace('\\', '/', $name), '/');

        if ($name === '' || !preg_match('#^[A-Za-z][A-Za-z0-9_\-]*(/[A-Za-z][A-Za-z0-9_\-]*)*$#', $name)) {
            throw new \InvalidArgumentException(
                "Invalid {$label}: use letters, numbers, _ and / for folders (e.g. Admin/Dashboard)."
            );
        }

        $parts = explode('/', $name);
        $base  = (string) array_pop($parts);

        return [array_map(self::snake(...), $parts), $base];
    }

    /**
     * Writes a new file. Creates directories. Never overwrites.
     *
     * @throws files_exist_exception If the file already exists.
     */
    public static function write_file(string $absolutePath, string $contents): void
    {
        self::write_files([$absolutePath => $contents]);
    }

    /**
     * Writes a set of new files: all or nothing.
     *
     * Checks every destination before writing the first one. If any already exists, no
     * file is created or changed and the exception lists the ones that exist. There is no --force:
     * an existing file may have been customized and is never overwritten.
     *
     * @param array<string, string> $files absolute path => contents
     * @param list<string>          $also  Other paths that, if they exist, also block generation.
     * @param bool                  $lf    Writes line breaks as LF (generated stubs); false copies them as they came.
     * @throws files_exist_exception
     */
    public static function write_files(array $files, array $also = [], bool $lf = true): void
    {
        $existing = [];

        foreach (array_merge(array_keys($files), $also) as $path) {
            if (file_exists($path)) {
                $existing[] = self::relative($path);
            }
        }

        if ($existing !== []) {
            throw new files_exist_exception(array_values(array_unique($existing)));
        }

        foreach ($files as $path => $contents) {
            $dir = dirname($path);

            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Could not create the directory: {$dir}");
            }

            // Always LF: the stubs live in the framework code and, in a checkout with
            // core.autocrlf, would arrive as CRLF (or mixed with the generators' \n).
            if ($lf) {
                $contents = str_replace("\r\n", "\n", $contents);
            }

            // x: fails if the file appears between the check and the write.
            $handle = @fopen($path, 'x');

            if ($handle === false || fwrite($handle, $contents) === false) {
                throw new \RuntimeException('Failed to write: ' . self::relative($path));
            }

            fclose($handle);
        }
    }

    /**
     * Shows the error of a make:* command. Existing files are not a usage error:
     * the message goes out on its own, without the "Usage:".
     */
    public static function fail(output $out, \Throwable $e, callable $usage): int
    {
        if ($e instanceof files_exist_exception) {
            foreach (explode("\n", $e->getMessage()) as $line) {
                $out->error($line);
            }

            return 1;
        }

        $out->error('ERROR: ' . $e->getMessage());
        $usage($out);

        return 1;
    }

    /**
     * Path relative to the project root (for echo).
     */
    public static function relative(string $absolutePath): string
    {
        $base = str_replace('\\', '/', kernel::base_path());
        $path = str_replace('\\', '/', $absolutePath);

        if (str_starts_with($path, $base . '/')) {
            return substr($path, strlen($base) + 1);
        }

        return $path;
    }

    /**
     * Extracts flags and positional arguments from argv (after the command).
     *
     * @param list<string> $argv
     * @return array{0: list<string>, 1: array<string, string|bool>}
     */
    public static function parse_argv(array $argv): array
    {
        $positionals = [];
        $flags       = [];

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '-m' || $arg === '--migration') {
                $flags['migration'] = true;
                continue;
            }

            if ($arg === '--uuid') {
                $flags['uuid'] = true;
                continue;
            }

            if ($arg === '--resource') {
                $flags['resource'] = true;
                continue;
            }

            if ($arg === '--no-uuid') {
                $flags['uuid'] = false;
                continue;
            }

            if (str_starts_with($arg, '--prefix=')) {
                $flags['prefix'] = substr($arg, 9);
                continue;
            }

            if (str_starts_with($arg, '--table=')) {
                $flags['table'] = substr($arg, 8);
                continue;
            }

            if (str_starts_with($arg, '--alias=')) {
                $flags['alias'] = substr($arg, 8);
                continue;
            }

            if (str_starts_with($arg, '--module=')) {
                $flags['module'] = substr($arg, 9);
                continue;
            }

            if (str_starts_with($arg, '--command=')) {
                $flags['command'] = substr($arg, 10);
                continue;
            }

            if ($arg === '--unit') {
                $flags['unit'] = true;
                continue;
            }

            if (str_starts_with($arg, '--model=')) {
                $flags['model'] = substr($arg, 8);
                continue;
            }

            if (str_starts_with($arg, '--')) {
                throw new \InvalidArgumentException("Unknown flag: {$arg}");
            }

            $positionals[] = $arg;
        }

        return [$positionals, $flags];
    }
}
