<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

/**
 * Trilha de auditoria (trait auditable): quem mudou o quê, quando e de onde.
 * Lida pelo model MUCRM\engine\audit\audit e por $registro->audits.
 */
return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('audits', function (blueprint $table) {
            $table->id();
            $table->string('auditable_type', 150);
            $table->string('auditable_id', 64);
            $table->string('event', 20);
            $table->long_text('old_values')->nullable();
            $table->long_text('new_values')->nullable();
            $table->string('user_type', 150)->nullable();
            $table->string('user_id', 64)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->date_time('created_at')->use_current();

            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['user_type', 'user_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('audits');
    }
};
