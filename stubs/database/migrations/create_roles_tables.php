<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

/**
 * Papéis no banco (trait has_roles no user): o admin cria o papel, marca as
 * permissões e dá o papel aos usuários, sem deploy.
 *
 *   roles            o papel ("supervisor-vendas")
 *   permission_role  as permissões de cada papel ("invoice.approve", "customer.*")
 *   role_user        quem tem cada papel (tipo + id do usuário: serve para qualquer guard)
 */
return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('roles', function (blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        schema::create_if_not_exists('permission_role', function (blueprint $table) {
            $table->id();
            $table->unsigned_big_integer('role_id');
            $table->string('permission', 150);

            $table->unique(['role_id', 'permission']);
            $table->index('permission');
        });

        schema::create_if_not_exists('role_user', function (blueprint $table) {
            $table->id();
            $table->unsigned_big_integer('role_id');
            $table->string('user_type', 150);
            $table->string('user_id', 64);
            $table->date_time('created_at')->nullable();

            $table->unique(['role_id', 'user_type', 'user_id']);
            $table->index(['user_type', 'user_id']);
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('role_user');
        schema::drop_if_exists('permission_role');
        schema::drop_if_exists('roles');
    }
};
