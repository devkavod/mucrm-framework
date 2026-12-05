<?php

namespace MUCRM\engine\database\migrations;

/**
 * Base das migrations. Cada arquivo de database/migrations devolve uma classe anônima:
 *
 *   return new class extends migration
 *   {
 *       public function up(): void
 *       {
 *           schema::create('mucrm_news', function (blueprint $table) {
 *               $table->id();
 *               $table->string('title');
 *               $table->timestamps();
 *           });
 *       }
 *
 *       public function down(): void
 *       {
 *           schema::drop_if_exists('mucrm_news');
 *       }
 *   };
 */
abstract class migration
{
    /**
     * Reservado: o migrator não executa migrations dentro de transação
     * (no MySQL, DDL faz commit implícito).
     */
    public bool $withinTransaction = false;

    /** Aplica a migration. */
    abstract public function up(): void;

    /** Desfaz o que up() fez (usado por rollback, reset e refresh). */
    abstract public function down(): void;
}
