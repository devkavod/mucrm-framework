<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('queue_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100)->default('default');
            $table->string('signature')->nullable()->unique();
            $table->long_text('payload');
            $table->integer('attempts')->default(0);
            $table->date_time('reserved_at')->nullable();
            $table->date_time('available_at');
            $table->date_time('created_at')->use_current();
            $table->long_text('last_error')->nullable();

            $table->index(['reserved_at', 'available_at']);
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('queue_jobs');
    }
};
