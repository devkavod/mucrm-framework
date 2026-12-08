<?php

namespace MUCRM\engine\database\migrations;

use MUCRM\engine\database\connection;
use MUCRM\engine\schema\schema;

/**
 * Registro das migrations executadas (tabela migration_history).
 *
 * Colunas: migration (nome do arquivo), batch (lote) e created_tables (as tabelas que a
 * migration criou, separadas por vírgula). O migrate:fresh apaga exatamente essas tabelas:
 * uma tabela que já existia antes da migration (ex.: do servidor do jogo, num
 * create_if_not_exists) não é anotada e nunca é apagada.
 */
final class repository
{
    public const TABLE = 'migration_history';

    /**
     * Nomes que as tabelas do framework tinham antes (prefixo mucrm_) => nome atual.
     * O primeiro migrate depois da atualização renomeia as que encontrar.
     */
    private const OLD_NAMES = [
        'mucrm_migrations'  => self::TABLE,
        'mucrm_jobs'        => 'queue_jobs',
        'mucrm_failed_jobs' => 'queue_failed_jobs',
        'mucrm_api_tokens'  => 'api_tokens',
    ];

    /** A tabela de registro já foi conferida nesta execução. */
    private bool $ready = false;

    /**
     * Cria a tabela de registro, se ainda não existir (e a coluna created_tables, nas criadas antes dela).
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
     * Troca os nomes antigos das tabelas do framework (mucrm_jobs...) pelos atuais
     * (queue_jobs...), também no que o registro anotou em created_tables. Só renomeia
     * quando a tabela nova ainda não existe; num banco novo, não faz nada.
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
     *
     * @param list<string> $tables Tabelas que a migration criou (vazio: nenhuma, ex.: só alterou colunas).
     */
    public function log(string $migration, int $batch, array $tables = []): void
    {
        connection::get_instance()->statement(
            'INSERT INTO ' . self::TABLE . ' (migration, batch, created_tables) VALUES (?, ?, ?)',
            [$migration, $batch, implode(',', $tables)]
        );
    }

    /**
     * Tabelas criadas por cada migration, da migration mais recente para a mais antiga.
     * null: a migration foi registrada antes de existir a coluna created_tables (tabelas não anotadas).
     *
     * @return array<string, list<string>|null> Migration => tabelas, na ordem em que foram criadas.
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
        $this->ready = false;
    }
}
