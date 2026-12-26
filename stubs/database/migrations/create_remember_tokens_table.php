<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

/**
 * "Stay signed in" (auth::attempt(..., remember: true)): one row per device. Only the hash
 * of the cookie's secret is stored, so a copy of the table is not enough to sign in.
 */
return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('remember_tokens', function (blueprint $table) {
            $table->id();
            $table->string('guard', 50);
            $table->string('user_id', 64);
            $table->string('selector', 24)->unique();
            $table->string('token', 64);
            $table->string('password_mark', 64);
            $table->date_time('expires_at');
            $table->date_time('created_at');

            $table->index(['guard', 'user_id']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('remember_tokens');
    }
};
