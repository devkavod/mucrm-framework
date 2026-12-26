<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\migrations\migrator;
use MUCRM\engine\database\migrations\migrator_exception;

/**
 * Creates and changes the database tables, following the migration files:
 *
 *   migrate            runs the migrations that have not run yet
 *   migrate:rollback   undoes the last ones
 *   migrate:reset      undoes all of them
 *   migrate:refresh    undoes all of them and runs them again
 *   migrate:fresh      deletes all the tables and runs every migration
 *   migrate:status     lists which ones have run
 *
 * Options: --path= (migrations folder), --step= (rollback), --pretend (prints the SQL
 * without running it), --force (required outside local, testing and development, except for
 * migrate:status and --pretend, which change nothing) and --seed (migrate, migrate:refresh and
 * migrate:fresh: runs database_seeder at the end, like db:seed). Any other option is an error
 * and nothing runs.
 *
 * The file storage/framework/migrate.lock stops two runs at the same time
 * (the CLI and MUCRM Studio use the same command); migrate:status only reads and does not use it.
 */
final class migrate_command
{
    /** Commands that accept --seed. */
    private const WITH_SEED = ['migrate', 'migrate:refresh', 'migrate:fresh'];

    /**
     * Runs the command.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
     */
    public function handle(array $argv, output $out): int
    {
        $action  = application::command_name($argv);

        try {
            $options = $this->parse_options($action, $argv);
        } catch (\InvalidArgumentException $e) {
            $out->error($e->getMessage());
            $out->error($this->usage($action));

            return 1;
        }

        $path      = $options['path'] ?? null;
        $read_only = $action === 'migrate:status' || ($options['pretend'] ?? false) === true;

        if (!$read_only && ($options['force'] ?? false) !== true && application::is_production()) {
            $out->error("Production environment: use --force to continue.");

            return 1;
        }

        // Only one run at a time. The terminal and MUCRM Studio use this same command, so they share
        // the lock. migrate:status only reads and does not need it.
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
                // Show what ran before the error (e.g. migrations already undone).
                foreach ($migrator->notes() as $note) {
                    $out->line($note);
                }

                $out->error('ERROR: ' . application::error_message($e));

                return 1;
            }

            foreach ($migrator->notes() as $note) {
                $out->line($note);
            }

            if ($action === 'migrate') {
                about_command::warn_missing_address($out);
            }

            // --seed: now that the tables are ready, run database_seeder (like db:seed).
            if (($options['seed'] ?? false) === true && in_array($action, self::WITH_SEED, true)) {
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
     * Locks storage/framework/migrate.lock, so another run cannot start.
     * The operating system releases the lock if the process ends unexpectedly.
     *
     * @return resource|null null when another run already holds the lock
     */
    private function acquire_lock()
    {
        $folder = storage_path('framework');

        // A copy of the project may come without this empty folder.
        if (!is_dir($folder)) {
            @mkdir($folder, 0775, true);
        }

        $handle = @fopen($folder . '/migrate.lock', 'c');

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
     * Reads the options and checks them.
     *
     * @param list<string> $argv
     * @return array<string, mixed>
     * @throws \InvalidArgumentException Unknown option or invalid value.
     */
    private function parse_options(string $action, array $argv): array
    {
        $options = [];

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '--pretend') {
                $options['pretend'] = true;
            } elseif ($arg === '--force') {
                $options['force'] = true;
            } elseif ($arg === '--seed' && in_array($action, self::WITH_SEED, true)) {
                $options['seed'] = true;
            } elseif (str_starts_with($arg, '--path=')) {
                $options['path'] = substr($arg, 7);

                if (!is_dir($options['path'])) {
                    throw new \InvalidArgumentException("The folder does not exist: {$options['path']}");
                }
            } elseif (str_starts_with($arg, '--step=') && $action === 'migrate:rollback') {
                $step = substr($arg, 7);

                if (!ctype_digit($step) || (int) $step < 1) {
                    throw new \InvalidArgumentException('--step needs a number from 1.');
                }

                $options['step'] = (int) $step;
            } else {
                throw new \InvalidArgumentException("Unknown option: {$arg}");
            }
        }

        return $options;
    }

    private function usage(string $action): string
    {
        $extra = match (true) {
            in_array($action, self::WITH_SEED, true) => ' [--seed]',
            $action === 'migrate:rollback'           => ' [--step=1]',
            default                                  => '',
        };

        return "Usage: php mucrm {$action} [--path=dir]{$extra} [--pretend] [--force]";
    }
}
