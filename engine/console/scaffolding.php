<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * Functions the make:* and publish:* commands share: names, paths, files and arguments.
 */
final class scaffolding
{
    /** Words PHP does not accept as a class name. */
    private const RESERVED = [
        'abstract', 'and', 'array', 'as', 'bool', 'break', 'callable', 'case', 'catch', 'class', 'clone',
        'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty',
        'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'eval', 'exit', 'extends',
        'false', 'final', 'finally', 'float', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if',
        'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'int', 'interface', 'isset',
        'iterable', 'list', 'match', 'mixed', 'namespace', 'never', 'new', 'null', 'object', 'or', 'parent',
        'print', 'private', 'protected', 'public', 'readonly', 'require', 'require_once', 'return', 'self',
        'static', 'string', 'switch', 'throw', 'trait', 'true', 'try', 'unset', 'use', 'var', 'void',
        'while', 'xor', 'yield',
    ];

    /**
     * Converts a name to snake_case: UserData / user-data / user_data → user_data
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
     * Adds the suffix, if the name does not have it yet (_handler, _job, _data...).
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
     * Makes a simple English plural, for the table name.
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
     * Checks that the name has only a-z, 0-9 and _.
     *
     * @throws \InvalidArgumentException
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
     * Refuses a new class that PHP could not load: its name is a reserved word (class list) or the same
     * name as something the file imports (class data extends data).
     *
     * @throws \InvalidArgumentException
     */
    private static function assert_class_loads(string $contents): void
    {
        if (!preg_match('/^(?:final |abstract )*class (\w+)/m', $contents, $match)) {
            return;
        }

        $class = strtolower($match[1]);

        if (in_array($class, self::RESERVED, true)) {
            throw new \InvalidArgumentException("'{$class}' is a reserved word in PHP and cannot be a class name. Choose another name.");
        }

        // Accepts: use A\b;  and  use A\{b, c};
        preg_match_all('/^use ([^;]+);/m', $contents, $imports);

        foreach (preg_split('/[{},]/', implode(',', $imports[1])) ?: [] as $import) {
            $imported = strtolower((string) preg_replace('/^.*\\\\/', '', trim($import)));

            if ($imported === $class) {
                throw new \InvalidArgumentException("'{$class}' is the name of a framework class this file uses. Choose another name.");
            }
        }
    }

    /**
     * Splits a path into its folders. Refuses '..' and an absolute path.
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
     * Converts to PascalCase: UserProfile / user_profile / user-profile / userProfile → UserProfile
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
     * Writes a new file and creates its folders. Never overwrites.
     *
     * @throws files_exist_exception If the file already exists.
     */
    public static function write_file(string $absolutePath, string $contents): void
    {
        self::write_files([$absolutePath => $contents]);
    }

    /**
     * Writes several new files: all of them or none.
     *
     * Checks every destination before writing the first one. If any already exists, no
     * file is created or changed, and the error lists the ones that exist. There is no --force:
     * an existing file may have been customized and is never overwritten.
     *
     * @param array<string, string> $files absolute path => contents
     * @param list<string>          $also  Other paths that, if they exist, also stop everything.
     * @param bool                  $lf    true writes the line breaks as LF (the Linux format); false keeps the original ones.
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
            if (str_ends_with($path, '.php')) {
                self::assert_class_loads($contents);
            }
        }

        foreach ($files as $path => $contents) {
            $dir = dirname($path);

            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Could not create the directory: {$dir}");
            }

            // Always \n: Git on Windows may change the framework's files to \r\n (core.autocrlf), and the
            // new file would have both.
            if ($lf) {
                $contents = str_replace("\r\n", "\n", $contents);
            }

            // 'x' gives an error if someone created the file after the check above.
            $handle = @fopen($path, 'x');

            if ($handle === false || fwrite($handle, $contents) === false) {
                throw new \RuntimeException('Failed to write: ' . self::relative($path));
            }

            fclose($handle);
        }
    }

    /**
     * Shows the error of a make:* command. When the problem is a file that already exists,
     * only the message is shown, without the "Usage:".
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
     * Returns the path from the project root, to show on the terminal.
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
     * Separates what was typed after the command: arguments and options (--name or --name=value).
     *
     * @param list<string>      $argv
     * @param list<string>|null $allowed Options the command has (e.g. ['module', 'alias']); null: all of them.
     * @param int               $max     How many arguments the command takes.
     * @return array{0: list<string>, 1: array<string, string|bool>}
     * @throws \InvalidArgumentException An option the command does not have, or too many arguments.
     */
    public static function parse_argv(array $argv, ?array $allowed = null, int $max = PHP_INT_MAX): array
    {
        [$positionals, $flags] = self::read_argv($argv);

        foreach (array_keys($flags) as $flag) {
            if ($allowed !== null && !in_array($flag, $allowed, true)) {
                throw new \InvalidArgumentException("This command does not have the option --{$flag}.");
            }
        }

        if (count($positionals) > $max) {
            throw new \InvalidArgumentException('Unexpected argument: ' . $positionals[$max]);
        }

        return [$positionals, $flags];
    }

    /**
     * Does the work of parse_argv(), without checking the options.
     *
     * @param list<string> $argv
     * @return array{0: list<string>, 1: array<string, string|bool>}
     */
    private static function read_argv(array $argv): array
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

            if (str_starts_with($arg, '--event=')) {
                $flags['event'] = substr($arg, 8);
                continue;
            }

            if ($arg === '--queue') {
                $flags['queue'] = true;
                continue;
            }

            if (in_array($arg, ['--php', '--vue', '--react', '--activate'], true)) {
                $flags[substr($arg, 2)] = true;
                continue;
            }

            if (str_starts_with($arg, '--theme=')) {
                $flags['theme'] = substr($arg, 8);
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

            if (str_starts_with($arg, '-')) {
                throw new \InvalidArgumentException("Unknown flag: {$arg}");
            }

            $positionals[] = $arg;
        }

        return [$positionals, $flags];
    }
}
