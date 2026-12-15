<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\seeders\seeder;

/**
 * db:seed — writes seeder data into the database.
 *
 *   php mucrm db:seed                        runs database/seeders/database_seeder.php
 *   php mucrm db:seed --class=brand_seeder   runs only that seeder
 *   php mucrm db:seed --class="MUCRM\modules\blog\seeders\post_seeder"   a module seeder
 *   php mucrm migrate:refresh --seed         recreates the tables and runs database_seeder
 *
 * --force is required when system.environment is production.
 */
final class db_seed_command
{
    /** Seeder run when --class is not passed. */
    public const DEFAULT_SEEDER = 'database_seeder';

    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        $class = self::DEFAULT_SEEDER;
        $force = false;

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '--force') {
                $force = true;
            } elseif (str_starts_with($arg, '--class=') && trim(substr($arg, 8)) !== '') {
                $class = trim(substr($arg, 8));
            } else {
                $out->error("Unknown option: {$arg}");
                $out->error('Usage: php mucrm db:seed [--class=brand_seeder] [--force]');

                return 1;
            }
        }

        if (!$force && $this->is_production()) {
            $out->error('Production environment: use --force to continue.');

            return 1;
        }

        return $this->seed($class, $out);
    }

    /**
     * Runs the seeder and shows progress. Also used by migrate --seed.
     *
     * @return int Exit code: 0 on success.
     */
    public function seed(string $class, output $out): int
    {
        try {
            $note = static function (string $line) use ($out): void {
                $out->line($line);
            };

            seeder::make($class, $note)->execute();
        } catch (\Throwable $e) {
            $out->error('ERROR: ' . $e->getMessage());

            if ($class === self::DEFAULT_SEEDER && !is_file(base_path('database/seeders/database_seeder.php'))) {
                $out->error('Create the main seeder with: php mucrm make:seeder database_seeder');
            }

            return 1;
        }

        $out->line('Database seeded.');

        return 0;
    }

    private function is_production(): bool
    {
        $env = function_exists('config') ? (string) config('system.environment', 'local') : 'local';

        return strtolower($env) === 'production';
    }
}
