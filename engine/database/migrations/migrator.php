<?php

namespace MUCRM\engine\database\migrations;

use MUCRM\engine\schema\schema;

/**
 * Runs the migrations and records what already ran in the migration_history table,
 * grouped into batches. Used by the migrate command.
 *
 *   $migrator = new migrator();
 *   $migrator->run();
 *
 *   foreach ($migrator->notes() as $line) {
 *       echo $line, PHP_EOL;
 *   }
 *
 * With pretend(true), the SQL is written to the notes instead of being executed.
 */
final class migrator
{
    private repository $repository;

    private string $path;

    /** Also reads app/modules/{module}/migrations (only with the default folder). */
    private bool $modules;

    private bool $pretend = false;

    /** @var list<string> */
    private array $notes = [];

    /**
     * @param string|null $path Migrations folder; default: database/migrations plus the
     *                          module migration folders (app/modules/{module}/migrations).
     *                          When a folder is given, only that one is read.
     */
    public function __construct(?string $path = null)
    {
        $this->repository = new repository();
        $this->path       = $path ?? base_path('database/migrations');
        $this->modules    = $path === null;
    }

    /**
     * Changes the migrations folder (only that one is read, not the modules').
     */
    public function set_path(string $path): self
    {
        $this->path    = $path;
        $this->modules = false;

        return $this;
    }

    /**
     * Folders that are read, in order: the main one and the modules'.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        $paths = [$this->path];

        if ($this->modules) {
            $modules = \MUCRM\engine\core\kernel::base_path('app/modules');
            $dirs    = glob($modules . '/*/migrations', GLOB_ONLYDIR) ?: [];
            sort($dirs);

            foreach ($dirs as $dir) {
                $paths[] = $dir;
            }
        }

        return $paths;
    }

    /**
     * Turns on pretend mode: SQL goes to the notes and nothing is executed or recorded.
     */
    public function pretend(bool $value = true): self
    {
        $this->pretend = $value;

        return $this;
    }

    /**
     * Messages from the last run (migrations executed, rolled back, pretended SQL).
     *
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * Runs the pending migrations (or the given files) in a new batch.
     *
     * @param list<string>|null $files File paths; null uses pending().
     * @return list<string> Names of the migrations that ran.
     * @throws migrator_exception On the first migration that fails.
     */
    public function run(?array $files = null): array
    {
        $this->guard_production();
        $this->repository->ensure_table();

        $files   = $files ?? $this->pending();
        $ran     = [];
        $batch   = $this->repository->get_last_batch_number() + 1;

        if ($files === []) {
            $this->note('Nothing to migrate.');

            return [];
        }

        foreach ($files as $file) {
            $name = $this->migration_name($file);
            $this->note(($this->pretend ? 'Pretending to run: ' : 'Migrating: ') . $name);

            if ($this->pretend) {
                schema::pretend(true);
            }

            try {
                $migration = $this->resolve($file);

                // Tables that already exist, so the log can record the ones this migration creates.
                $before = $this->pretend ? [] : $this->table_map();

                $migration->up();

                if ($this->pretend) {
                    foreach (schema::pretend_sql() as $sql) {
                        $this->note('  ' . $sql);
                    }
                    schema::pretend(false);
                } else {
                    $this->repository->log($name, $batch, $this->new_tables($before, $file));
                }

                $ran[] = $name;
                $this->note(($this->pretend ? 'Pretended: ' : 'Migrated:  ') . $name);
            } catch (\Throwable $e) {
                schema::pretend(false);
                throw new migrator_exception(
                    "Falha ao executar migration [{$name}]: " . $e->getMessage(),
                    (int) $e->getCode(),
                    $e
                );
            }
        }

        return $ran;
    }

    /**
     * Rolls back the latest batches, running down() from the newest migration to the oldest.
     *
     * @param int $steps Number of batches (minimum 1).
     * @return list<string> Names of the migrations that were rolled back.
     * @throws migrator_exception If a migration file is missing or down() fails.
     */
    public function rollback(int $steps = 1): array
    {
        $this->guard_production();
        $this->repository->ensure_table();

        $rolled = [];

        for ($i = 0; $i < max(1, $steps); $i++) {
            $batch = $this->repository->get_last_batch_number();

            if ($batch === 0) {
                if ($rolled === []) {
                    $this->note('Nothing to rollback.');
                }

                break;
            }

            foreach ($this->repository->get_migrations_by_batch($batch) as $name) {
                $file = $this->find_file($name);

                if ($file === null) {
                    throw new migrator_exception("Arquivo da migration [{$name}] não encontrado para rollback.");
                }

                $this->note(($this->pretend ? 'Pretending to rollback: ' : 'Rolling back: ') . $name);

                if ($this->pretend) {
                    schema::pretend(true);
                }

                try {
                    $migration = $this->resolve($file);
                    $migration->down();

                    if ($this->pretend) {
                        foreach (schema::pretend_sql() as $sql) {
                            $this->note('  ' . $sql);
                        }
                        schema::pretend(false);
                    } else {
                        $this->repository->delete($name);
                    }

                    $rolled[] = $name;
                    $this->note(($this->pretend ? 'Pretended rollback: ' : 'Rolled back:  ') . $name);
                } catch (\Throwable $e) {
                    schema::pretend(false);
                    throw new migrator_exception(
                        "Falha no rollback de [{$name}]: " . $e->getMessage(),
                        (int) $e->getCode(),
                        $e
                    );
                }
            }
        }

        return $rolled;
    }

    /**
     * Rolls back every batch.
     *
     * @return list<string> Names of the migrations that were rolled back.
     */
    public function reset(): array
    {
        $this->guard_production();
        $batches = $this->repository->get_migration_batches();

        if ($batches === []) {
            $this->note('Nothing to rollback.');

            return [];
        }

        $count = count(array_unique(array_values($batches)));

        return $this->rollback($count);
    }

    /**
     * Rolls back every batch and runs all migrations again.
     *
     * @return list<string> Names of the migrations that ran.
     */
    public function refresh(): array
    {
        $this->reset();

        return $this->run();
    }

    /**
     * Drops the tables the migrations created, drops the migration log, and runs
     * everything again (without calling down()).
     *
     * Each migration records the tables it created, under any name (see
     * repository). Tables that already existed before the migration stay (a
     * legacy table created with create_if_not_exists, for example), as do tables from other systems.
     *
     * @return list<string> Names of the migrations that ran.
     */
    public function fresh(): array
    {
        $this->guard_production();

        $existing = $this->table_map();

        // From the newest migration to the oldest and, within each one, in reverse
        // creation order: foreign keys between the tables do not get in the way.
        foreach ($this->repository->get_created_tables() as $migration => $tables) {
            $tables ??= $this->unrecorded_tables($migration);

            foreach (array_reverse($tables) as $table) {
                $key = strtolower($table);

                if (!isset($existing[$key])) {
                    continue;
                }

                $this->note('Dropping: ' . $existing[$key]);

                if (!$this->pretend) {
                    schema::drop_if_exists($existing[$key]);
                }

                unset($existing[$key]);
            }
        }

        if ($existing !== []) {
            $this->note('Kept ' . count($existing) . ' table(s) not created by the migrations: ' . implode(', ', $existing));
        }

        if (!$this->pretend) {
            $this->repository->delete_repository();
        }

        return $this->run();
    }

    /**
     * Status of each migration: Ran, Pending, or Missing
     * (recorded in the database, but the file is gone).
     *
     * @return list<array{name: string, status: string, batch: int|null}>
     */
    public function status(): array
    {
        $this->repository->ensure_table();
        $ran     = $this->repository->get_migration_batches();
        $files   = $this->migration_files();
        $status  = [];

        foreach ($files as $file) {
            $name = $this->migration_name($file);
            $status[] = [
                'name'   => $name,
                'status' => array_key_exists($name, $ran) ? 'Ran' : 'Pending',
                'batch'  => $ran[$name] ?? null,
            ];
        }

        foreach ($ran as $name => $batch) {
            $found = false;

            foreach ($status as $row) {
                if ($row['name'] === $name) {
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                $status[] = [
                    'name'   => $name,
                    'status' => 'Missing',
                    'batch'  => $batch,
                ];
            }
        }

        return $status;
    }

    /**
     * @return list<string> Absolute paths of migrations that have not run yet.
     */
    public function pending(): array
    {
        $this->repository->ensure_table();
        $ran = $this->repository->get_ran();

        return array_values(array_filter(
            $this->migration_files(),
            fn (string $file): bool => !in_array($this->migration_name($file), $ran, true)
        ));
    }

    /**
     * .php files from every folder (see paths()), ordered by file name, which starts
     * with the date: app and module migrations run together, in the order they were created.
     *
     * @return list<string>
     * @throws migrator_exception If two folders have a migration with the same name.
     */
    public function migration_files(): array
    {
        $files = [];

        foreach ($this->paths() as $path) {
            if (!is_dir($path)) {
                continue;
            }

            foreach (glob(rtrim($path, '/\\') . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
                $name = $this->migration_name($file);

                if (isset($files[$name])) {
                    throw new migrator_exception(
                        "Duas migrations com o nome [{$name}]: {$files[$name]} e {$file}. Renomeie uma delas."
                    );
                }

                $files[$name] = $file;
            }
        }

        ksort($files, SORT_STRING);

        return array_values($files);
    }

    /**
     * Tables of a migration recorded before the created_tables column, which has no
     * tables written down. Without that note, only the ones that are certainly its own count: those from
     * schema::create() (which fails if the table already exists) and those with the mucrm_ prefix. One from
     * create_if_not_exists without the prefix may have come from before (a legacy system, for example) and stays.
     * A migrate:refresh records them all again, this time with the tables written down.
     *
     * @return list<string>
     */
    private function unrecorded_tables(string $migration): array
    {
        $file = $this->find_file($migration);

        if ($file === null) {
            return [];
        }

        $source = (string) file_get_contents($file);
        $strict = array_map('strtolower', self::created_tables($source, true));

        return array_values(array_filter(
            self::created_tables($source),
            static fn (string $table): bool => strtolower($table) !== strtolower(repository::TABLE)
                && (in_array(strtolower($table), $strict, true) || str_starts_with(strtolower($table), 'mucrm_'))
        ));
    }

    /**
     * Tables that appeared in the database during the migration, in the order the file creates them
     * (fresh drops them in reverse).
     *
     * @param array<string, string> $before Tables before the migration (lowercase => name).
     * @return list<string>
     */
    private function new_tables(array $before, string $file): array
    {
        $created = array_diff_key($this->table_map(), $before);
        $ordered = [];

        foreach (self::created_tables((string) file_get_contents($file)) as $table) {
            $key = strtolower($table);

            if (isset($created[$key])) {
                $ordered[$key] = $created[$key];
            }
        }

        // Ones the file does not create with a literal name (a name in a variable, for example) go at the end.
        return array_values($ordered + $created);
    }

    /**
     * Database tables, without the migrations log table.
     *
     * @return array<string, string> Lowercase name => name.
     */
    private function table_map(): array
    {
        $map = [];

        foreach ($this->list_tables() as $table) {
            $map[strtolower($table)] = $table;
        }

        unset($map[strtolower(repository::TABLE)]);

        return $map;
    }

    /**
     * Literal names passed to schema::create()/create_if_not_exists() in a PHP file.
     *
     * @param bool $onlyCreate Only those from schema::create() (which fails if the table already exists).
     * @return list<string>
     */
    private static function created_tables(string $source, bool $onlyCreate = false): array
    {
        $tokens  = array_values(array_filter(
            token_get_all($source),
            static fn ($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $methods = $onlyCreate ? ['create'] : ['create', 'create_if_not_exists', 'createifnotexists'];
        $tables  = [];

        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || !in_array(strtolower($token[1]), $methods, true)) {
                continue;
            }

            $colon  = $tokens[$i - 1] ?? null;
            $class  = $tokens[$i - 2] ?? null;
            $paren  = $tokens[$i + 1] ?? null;
            $string = $tokens[$i + 2] ?? null;

            $isSchema = is_array($colon) && $colon[0] === T_DOUBLE_COLON
                && is_array($class) && preg_match('/(^|\\\\)schema$/i', $class[1]) === 1;

            if (!$isSchema || $paren !== '(' || !is_array($string) || $string[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }

            $name = substr($string[1], 1, -1);

            if (preg_match('/^[A-Za-z0-9_]+$/', $name) === 1) {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    private function resolve(string $file): migration
    {
        $migration = require $file;

        if (!$migration instanceof migration) {
            throw new migrator_exception(
                "A migration [{$file}] deve retornar uma instância de " . migration::class
            );
        }

        return $migration;
    }

    private function migration_name(string $file): string
    {
        return pathinfo($file, PATHINFO_FILENAME);
    }

    private function find_file(string $name): ?string
    {
        foreach ($this->migration_files() as $file) {
            if ($this->migration_name($file) === $name) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function list_tables(): array
    {
        $driver = (string) config('system.database.default');
        $db     = \MUCRM\engine\database\connection::get_instance();

        if ($driver === 'mysql') {
            $rows = $db->select(
                'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
        } else {
            $rows = $db->select(
                "SELECT TABLE_NAME AS name FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = 'dbo' AND TABLE_TYPE = 'BASE TABLE'"
            );
        }

        return array_map(static fn (object $row): string => (string) ($row->name ?? $row->NAME ?? ''), $rows);
    }

    private function guard_production(): void
    {
        // The production confirmation (--force) is done by migrate_command.
    }

    private function note(string $message): void
    {
        $this->notes[] = $message;
    }
}
