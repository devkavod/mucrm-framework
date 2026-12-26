<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\database\migrations\migration_creator;

/**
 * publish:storage, publish:auth and the others below — create in the project the file the framework
 * already reads on its own, with the defaults and comments.
 *
 *   php mucrm publish:storage       → config/storage.php   (public disk, private disk and S3)
 *   php mucrm publish:auth          → config/auth.php      (login model and API tokens)
 *   php mucrm publish:permissions   → app/permissions.php  (commented examples)
 *   php mucrm publish:security      → config/security.php  (CSP, HSTS and headers)
 *   php mucrm publish:audits        → database/migrations/{date}_create_audits_table.php
 *   php mucrm publish:roles         → database/migrations/{date}_create_roles_tables.php
 *   php mucrm publish:remember      → database/migrations/{date}_create_remember_tokens_table.php
 *
 * Without the config files everything works with the same values: creating them changes nothing
 * until you edit them.
 * It never overwrites a file that already exists. It does not start the framework.
 */
final class publish_file_command
{
    /** Command => file in the project. The original is in stubs/, with the same path. */
    public const FILES = [
        'publish:storage'     => 'config/storage.php',
        'publish:auth'        => 'config/auth.php',
        'publish:permissions' => 'app/permissions.php',
        'publish:security'    => 'config/security.php',
        'publish:cors'        => 'config/cors.php',
        'publish:rate-limits' => 'app/http/rate_limits.php',
    ];

    /**
     * Command => migration. The file gets today's timestamp in the name (it runs after the
     * ones the project already has); the original is in stubs/database/migrations/{name}.php.
     * If the project already has a migration with the same name, it is not created again.
     */
    public const MIGRATIONS = [
        'publish:audits'   => 'create_audits_table',
        'publish:roles'    => 'create_roles_tables',
        'publish:remember' => 'create_remember_tokens_table',
    ];

    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        $command = (string) ($argv[1] ?? '');
        $extra   = array_slice($argv, 2);

        if ($extra !== []) {
            $out->error('Unknown option: ' . $extra[0]);
            $out->error('Usage: php mucrm ' . $command);

            return 1;
        }

        if (isset(self::MIGRATIONS[$command])) {
            return $this->publish_migration($command, self::MIGRATIONS[$command], $out);
        }

        if (!isset(self::FILES[$command])) {
            $out->error('Unknown command: ' . $command);

            return 1;
        }

        $relative = self::FILES[$command];
        $target   = kernel::base_path($relative);
        $stub     = dirname(__DIR__, 2) . '/stubs/' . $relative;

        try {
            scaffolding::write_files([$target => (string) file_get_contents($stub)]);
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, static function (output $out) use ($command): void {
                $out->error('Usage: php mucrm ' . $command);
            });
        }

        $out->line('  created  ' . $relative);

        return 0;
    }

    private function publish_migration(string $command, string $name, output $out): int
    {
        $dir      = kernel::base_path('database/migrations');
        $existing = glob($dir . '/*_' . $name . '.php') ?: [];

        if ($existing !== []) {
            $out->error('ERROR: the project already has the migration: database/migrations/' . basename($existing[0]));
            $out->error('Usage: php mucrm ' . $command);

            return 1;
        }

        $relative = 'database/migrations/' . migration_creator::timestamp() . '_' . $name . '.php';
        $stub     = dirname(__DIR__, 2) . '/stubs/database/migrations/' . $name . '.php';

        try {
            scaffolding::write_files([kernel::base_path($relative) => (string) file_get_contents($stub)]);
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, static function (output $out) use ($command): void {
                $out->error('Usage: php mucrm ' . $command);
            });
        }

        $out->line('  created  ' . $relative);
        $out->line('  run      php mucrm migrate');

        return 0;
    }
}
