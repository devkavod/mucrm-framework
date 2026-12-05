<?php

namespace MUCRM\engine\database\migrations;

use MUCRM\engine\database\connection;
use MUCRM\engine\schema\schema;

/**
 * Registro das migrations executadas (tabela mucrm_migrations: migration, batch).
 */
final class repository
{
    public const TABLE = 'mucrm_migrations';

    /**
     * Cria a tabela de registro, se ainda não existir.
     */
    public function ensure_table(): void
    {
        if (schema::has_table(self::TABLE)) {
            return;
        }

        schema::create(self::TABLE, function ($table) {
            $table->id();
            $table->string('migration', 255)->unique();
            $table->integer('batch');
        });
    }

    /**
     * @return list<string> Migrations executadas, da mais antiga para a mais recente.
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
     * @return array<string, int> Migration => lote.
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
     * Número do último lote (0 se nenhuma migration foi executada).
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
     * @return list<string> Migrations do lote, da mais recente para a mais antiga.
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
     * Registra a migration como executada no lote informado.
     */
    public function log(string $migration, int $batch): void
    {
        connection::get_instance()->statement(
            'INSERT INTO ' . self::TABLE . ' (migration, batch) VALUES (?, ?)',
            [$migration, $batch]
        );
    }

    /**
     * Remove o registro da migration (após o rollback).
     */
    public function delete(string $migration): void
    {
        connection::get_instance()->statement(
            'DELETE FROM ' . self::TABLE . ' WHERE migration = ?',
            [$migration]
        );
    }

    /**
     * Exclui a tabela de registro (usado por migrate:fresh).
     */
    public function delete_repository(): void
    {
        schema::drop_if_exists(self::TABLE);
    }
}
