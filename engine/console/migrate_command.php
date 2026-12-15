<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\migrations\migrator;
use MUCRM\engine\database\migrations\migrator_exception;

/**
 * migrate, migrate:rollback, migrate:reset, migrate:refresh, migrate:fresh and migrate:status.
 *
 * Options: --path= (migrations folder), --step= (rollback), --pretend (prints the SQL
 * without running it), --force (required when system.environment is production) and --seed
 * (migrate, migrate:refresh and migrate:fresh: runs database_seeder at the end, like db:seed).
 *
 * A lock in storage/framework/migrate.lock stops two runs at the same time
 * (the CLI and MUCRM Studio use the same command); migrate:status does not use the lock.
 */
final class migrate_command
{
    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        $action  = application::command_name($argv);
        $options = $this->parse_options($argv);
        $path    = $options['path'] ?? null;

        if (($options['force'] ?? false) !== true && $this->is_production()) {
            $out->error("Production environment: use --force to continue.");

            return 1;
        }

        // One migration run at a time: the CLI and MUCRM Studio use this same
        // command and therefore the same lock. migrate:status only reads and does not need it.
        $lock = null;

        if ($action !== 'migrate:status') {
            $lock = $this->acquire_lock();

            if ($lock === null) {
                $out->error('Another migration run is in progress. Wait for it to finish and try again.');

                return 1;
            }
        }

        try {
            $migrator = new migrator($path);

            if (($options['pretend'] ?? false) === true) {
                $migrator->pretend(true);
            }

            try {
                match ($action) {
                    'migrate' => $migrator->run(),
                    'migrate:rollback' => $migrator->rollback((int) ($options['step'] ?? 1)),
                    'migrate:reset' => $migrator->reset(),
                    'migrate:refresh' => $migrator->refresh(),
                    'migrate:fresh' => $migrator->fresh(),
                    'migrate:status' => $this->print_status($migrator, $out),
                    default => throw new migrator_exception("Unknown action: {$action}"),
                };
            } catch (migrator_exception $e) {
                // Shows what already ran before the failure (e.g. migrations already rolled back).
                foreach ($migrator->notes() as $note) {
                    $out->line($note);
                }

                $out->error('ERROR: ' . $e->getMessage());

                return 1;
            }

            foreach ($migrator->notes() as $note) {
                $out->line($note);
            }

            // --seed: after the migrations, runs database_seeder (like db:seed).
            if (($options['seed'] ?? false) === true && in_array($action, ['migrate', 'migrate:refresh', 'migrate:fresh'], true)) {
                if (($options['pretend'] ?? false) === true) {
                    $out->line('--seed ignored with --pretend.');

                    return 0;
                }

                return (new db_seed_command())->seed(db_seed_command::DEFAULT_SEEDER, $out);
            }

            return 0;
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Exclusive lock (flock) on storage/framework/migrate.lock.
     * The operating system releases the lock if the process ends unexpectedly.
     *
     * @return resource|null null when another run already holds the lock
     */
    private function acquire_lock()
    {
        $handle = @fopen(storage_path('framework/migrate.lock'), 'c');

        if ($handle === false) {
            throw new migrator_exception('Could not create the migration lock at storage/framework/migrate.lock (check the write permission).');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private function print_status(migrator $migrator, output $out): void
    {
        $rows = $migrator->status();

        if ($rows === []) {
            $out->line("No migration found.");

            return;
        }

        $out->line(str_pad('Migration', 60) . str_pad('Batch', 8) . 'Status');
        $out->line(str_repeat('-', 80));

        foreach ($rows as $row) {
            $out->line(str_pad($row['name'], 60)
                . str_pad((string) ($row['batch'] ?? '-'), 8)
                . $row['status']);
        }
    }

    /**
     * @param list<string> $argv
     * @return array<string, mixed>
     */
    private function parse_options(array $argv): array
    {
        $options = [];

        foreach ($argv as $arg) {
            if ($arg === '--pretend') {
                $options['pretend'] = true;
            } elseif ($arg === '--force') {
                $options['force'] = true;
            } elseif ($arg === '--seed') {
                $options['seed'] = true;
            } elseif (str_starts_with($arg, '--path=')) {
                $options['path'] = substr($arg, 7);
            } elseif (str_starts_with($arg, '--step=')) {
                $options['step'] = max(1, (int) substr($arg, 7));
            }
        }

        return $options;
    }

    private function is_production(): bool
    {
        $env = function_exists('config') ? (string) config('system.environment', 'local') : 'local';

        return strtolower($env) === 'production';
    }
}
