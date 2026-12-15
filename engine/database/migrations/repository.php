<?php

namespace MUCRM\engine\database\migrations;

use MUCRM\engine\database\connection;
use MUCRM\engine\schema\schema;

/**
 * Record of migrations that have run (table migration_history).
 *
 * Columns: migration (file name), batch, and created_tables (the tables the
 * migration created, comma-separated). migrate:fresh drops exactly those tables:
 * a table that already existed before the migration (a game-server table in a
 * create_if_not_exists, for example) is not recorded and is never dropped.
 */
final class repository
{
    public const TABLE = 'migration_history';

    /**
     * Names the framework tables used to have (mucrm_ prefix) => current name.
     * The first migrate after the upgrade renames the ones it finds.
     */
    private const OLD_NAMES = [
        'mucrm_migrations'  => self::TABLE,
        'mucrm_jobs'        => 'queue_jobs',
        'mucrm_failed_jobs' => 'queue_failed_jobs',
        'mucrm_api_tokens'  => 'api_tokens',
    ];

    /** The history table has already been checked in this run. */
    private bool $ready = false;

    /**
     * Creates the history table if it does not exist yet (and the created_tables column on tables created before it).
     */
    public function ensure_table(): void
    {
        if ($this->ready) {
            return;
        }

        $this->rename_old_tables();

        if (!schema::has_table(self::TABLE)) {
            schema::create(self::TABLE, function ($table) {
                $table->id();
                $table->string('migration', 255)->unique();
                $table->integer('batch');
                $table->text('created_tables')->nullable();
            });
        } elseif (!schema::has_column(self::TABLE, 'created_tables')) {
            schema::table(self::TABLE, function ($table) {
                $table->text('created_tables')->nullable();
            });
        }

        $this->ready = true;
    }

    /**
     * Renames the framework's old table names (mucrm_jobs...) to the current ones
     * (queue_jobs...), including names stored in created_tables. Renames only
     * when the new table does not exist yet; on a fresh database it does nothing.
     */
    private function rename_old_tables(): void
    {
        $renamed = [];

        foreach (self::OLD_NAMES as $old => $new) {
            if (schema::has_table($old) && !schema::has_table($new)) {
                schema::rename($old, $new);
                $renamed[$old] = $new;
            }
        }

        if ($renamed === [] || !schema::has_table(self::TABLE) || !schema::has_column(self::TABLE, 'created_tables')) {
            return;
        }

        $db = connection::get_instance();

        foreach ($db->select('SELECT id, created_tables FROM ' . self::TABLE . ' WHERE created_tables IS NOT NULL') as $row) {
            $tables  = explode(',', (string) $row->created_tables);
            $updated = array_map(static fn (string $table): string => $renamed[$table] ?? $table, $tables);

            if ($updated !== $tables) {
                $db->statement(
                    'UPDATE ' . self::TABLE . ' SET created_tables = ? WHERE id = ?',
                    [implode(',', $updated), $row->id]
                );
            }
        }
    }

    /**
     * @return list<string> Migrations that have run, oldest first.
     */
    public function get_ran(): array
    {
        $this->ensure_table();

        $rows = connection::get_instance()->select(
            'SELECT migration FROM ' . self::TABLE . ' ORDER BY batch ASC, id ASC'
        );

        return array_map(static fn (object $row): string => (string) $row->migration, $rows);
    }

    /**
     * @return array<string, int> Migration => batch.
     */
    public function get_migration_batches(): array
    {
        $this->ensure_table();

        $rows = connection::get_instance()->select(
            'SELECT migration, batch FROM ' . self::TABLE . ' ORDER BY batch ASC, id ASC'
        );

        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row->migration] = (int) $row->batch;
        }

        return $map;
    }

    /**
     * Number of the latest batch (0 if no migration has run).
     */
    public function get_last_batch_number(): int
    {
        $this->ensure_table();

        $rows = connection::get_instance()->select(
            'SELECT MAX(batch) AS batch FROM ' . self::TABLE
        );

        return (int) ($rows[0]->batch ?? 0);
    }

    /**
     * @return list<string> Migrations in the batch, newest first.
     */
    public function get_migrations_by_batch(int $batch): array
    {
        $this->ensure_table();

        $rows = connection::get_instance()->select(
            'SELECT migration FROM ' . self::TABLE . ' WHERE batch = ? ORDER BY id DESC',
            [$batch]
        );

        return array_map(static fn (object $row): string => (string) $row->migration, $rows);
    }

    /**
     * Records the migration as run in the given batch.
     *
     * @param list<string> $tables Tables the migration created (empty: none, for example it only altered columns).
     */
    public function log(string $migration, int $batch, array $tables = []): void
    {
        connection::get_instance()->statement(
            'INSERT INTO ' . self::TABLE . ' (migration, batch, created_tables) VALUES (?, ?, ?)',
            [$migration, $batch, implode(',', $tables)]
        );
    }

    /**
     * Tables created by each migration, newest migration first.
     * null: the migration was recorded before the created_tables column existed (tables were not noted).
     *
     * @return array<string, list<string>|null> Migration => tables, in the order they were created.
     */
    public function get_created_tables(): array
    {
        $this->ensure_table();

        $rows = connection::get_instance()->select(
            'SELECT migration, created_tables FROM ' . self::TABLE . ' ORDER BY batch DESC, id DESC'
        );

        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row->migration] = $row->created_tables === null
                ? null
                : array_values(array_filter(explode(',', (string) $row->created_tables)));
        }

        return $map;
    }

    /**
     * Removes the migration's record (after rollback).
     */
    public function delete(string $migration): void
    {
        connection::get_instance()->statement(
            'DELETE FROM ' . self::TABLE . ' WHERE migration = ?',
            [$migration]
        );
    }

    /**
     * Drops the history table (used by migrate:fresh).
     */
    public function delete_repository(): void
    {
        schema::drop_if_exists(self::TABLE);
        $this->ready = false;
    }
}
