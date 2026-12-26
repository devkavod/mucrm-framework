<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use ReflectionClass;

/**
 * Finds the app commands, the same way it finds middlewares and jobs:
 *
 *   app/console/commands/*.php           namespace MUCRM\console\commands
 *   app/modules/{module}/commands/*.php  namespace MUCRM\modules\{module}\commands
 *
 * Each class extends console\command and declares $name. The name comes from the property (without
 * creating the object): listing the commands does not run app code.
 *
 * A command that cannot be used does not stop the others: it becomes a warning in "php mucrm" (repeated name,
 * a name the framework already has, an invalid name, a required argument after an optional one).
 */
final class command_registry
{
    /** A valid name: customers:import, billing:close-month, report. */
    public const NAME_PATTERN = '/^[a-z][a-z0-9-]*(:[a-z0-9][a-z0-9-]*)*$/';

    /** @var array<string, array{commands: array<string, class-string<command>>, problems: list<string>}> Commands already found, so the folders are read once. */
    private static array $cache = [];

    /**
     * Finds the app commands (name => class) and the warnings.
     *
     * @param list<string> $reserved Framework names (the app cannot use them).
     * @return array{commands: array<string, class-string<command>>, problems: list<string>}
     */
    public static function discover(array $reserved = [], ?string $basePath = null): array
    {
        $basePath = rtrim(str_replace('\\', '/', $basePath ?? kernel::base_path()), '/');

        if (isset(self::$cache[$basePath])) {
            return self::$cache[$basePath];
        }

        $commands = [];
        $problems = [];

        // File of each command, to show both files in the warning of a repeated name.
        $sources = [];

        foreach (self::files($basePath) as $file => $class) {
            $relative = ltrim(substr($file, strlen($basePath)), '/');

            if (!class_exists($class)) {
                // Composer did not find the class (or the file name is different from the class name): load the file.
                require_once $file;
            }

            if (!class_exists($class)) {
                $problems[] = "{$relative}: class {$class} was not found in the file";

                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || !$reflection->isSubclassOf(command::class)) {
                continue;
            }

            $defaults = $reflection->getDefaultProperties();
            $name     = (string) ($defaults['name'] ?? '');

            if (!preg_match(self::NAME_PATTERN, $name)) {
                $problems[] = $name === ''
                    ? "{$relative}: missing \$name (e.g. customers:import)"
                    : "{$relative}: invalid name [{$name}] (use lowercase letters, numbers, '-' and ':')";

                continue;
            }

            if (in_array($name, $reserved, true)) {
                $problems[] = "{$relative}: [{$name}] is already a framework command (ignored)";

                continue;
            }

            if (isset($commands[$name])) {
                $problems[] = "{$relative}: [{$name}] is repeated (keeping the one in {$sources[$name]})";

                continue;
            }

            $argumentProblem = self::argument_problem((array) ($defaults['arguments'] ?? []));

            if ($argumentProblem !== null) {
                $problems[] = "{$relative}: {$argumentProblem}";

                continue;
            }

            $commands[$name] = $class;
            $sources[$name]  = $relative;
        }

        ksort($commands);

        return self::$cache[$basePath] = ['commands' => $commands, 'problems' => $problems];
    }

    /** For tests: forgets the commands already found. */
    public static function flush(): void
    {
        self::$cache = [];
    }

    /**
     * Lists the command files and the class each one should have: the app first, then the modules.
     *
     * @return array<string, string>
     */
    private static function files(string $basePath): array
    {
        $roots = [$basePath . '/app/console/commands' => 'MUCRM\\console\\commands\\'];

        $modules = glob($basePath . '/app/modules/*/commands', GLOB_ONLYDIR) ?: [];
        sort($modules);

        foreach ($modules as $dir) {
            $roots[str_replace('\\', '/', $dir)] = 'MUCRM\\modules\\' . basename(dirname($dir)) . '\\commands\\';
        }

        $files = [];

        foreach ($roots as $dir => $namespace) {
            $found = glob($dir . '/*.php') ?: [];
            sort($found);

            foreach ($found as $file) {
                $files[str_replace('\\', '/', $file)] = $namespace . basename($file, '.php');
            }
        }

        return $files;
    }

    /**
     * Returns a warning when a required argument comes after an optional one: PHP could not tell
     * which of the two was given.
     *
     * @param array<string, string> $arguments
     */
    private static function argument_problem(array $arguments): ?string
    {
        $optionalSeen = null;

        foreach (array_keys($arguments) as $declared) {
            $declared = (string) $declared;

            if (str_ends_with($declared, '?')) {
                $optionalSeen = substr($declared, 0, -1);

                continue;
            }

            if ($optionalSeen !== null) {
                return "required argument <{$declared}> comes after optional <{$optionalSeen}>";
            }
        }

        return null;
    }

}
