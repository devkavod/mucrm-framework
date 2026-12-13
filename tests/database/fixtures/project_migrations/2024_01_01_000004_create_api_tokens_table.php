<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('api_tokens', function (blueprint $table) {
            $table->id();
            $table->string('tokenable_type');
            $table->string('tokenable_id');
            $table->string('name');
            $table->char('token', 64)->unique();
            $table->json('abilities')->nullable();
            $table->date_time('last_used_at')->nullable();
            $table->date_time('expires_at')->nullable();
            $table->date_time('created_at')->use_current();

            $table->index(['tokenable_type', 'tokenable_id']);
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('api_tokens');
    }
};
