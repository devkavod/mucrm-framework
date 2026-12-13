<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('queue_failed_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100);
            $table->long_text('payload');
            $table->long_text('exception');
            $table->date_time('failed_at');
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('queue_failed_jobs');
    }
};
