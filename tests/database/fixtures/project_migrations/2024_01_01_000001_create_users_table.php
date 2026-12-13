<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('users', function (blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('name', 80);
            $table->string('password');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('users');
    }
};
