<?php

namespace MUCRM\engine\database\migrations;

/**
 * Base for migrations. Each file in database/migrations returns an anonymous class:
 *
 *   return new class extends migration
 *   {
 *       public function up(): void
 *       {
 *           schema::create('news', function (blueprint $table) {
 *               $table->id();
 *               $table->string('title');
 *               $table->timestamps();
 *           });
 *       }
 *
 *       public function down(): void
 *       {
 *           schema::drop_if_exists('news');
 *       }
 *   };
 */
abstract class migration
{
    /**
     * Reserved: the migrator does not run migrations inside a transaction
     * (on MySQL, DDL commits implicitly).
     */
    public bool $withinTransaction = false;

    /** Applies the migration. */
    abstract public function up(): void;

    /** Undoes what up() did (used by rollback, reset, and refresh). */
    abstract public function down(): void;
}
