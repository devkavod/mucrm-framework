<?php

namespace MUCRM\Tests\auth;

use MUCRM\engine\auth\has_roles;
use MUCRM\engine\auth\permissions;
use MUCRM\engine\auth\role;
use MUCRM\engine\auth\roles;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;
use MUCRM\Tests\support\live_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Papéis no banco de verdade (MySQL e SQL Server), nas tabelas do publish:roles: a
 * consulta das permissões do usuário, os índices únicos e a ordem com as closures.
 * Cada teste cria um banco mucrm_t_roles_* e apaga no fim.
 */
class roles_live_test extends TestCase
{
    use live_database;

    protected function setUp(): void
    {
        cache_manager::use_array_stores(true);
        permissions::flush();
        model::flush_morph_map();
        model::flush_model_cache();
    }

    protected function tearDown(): void
    {
        permissions::flush();
        cache_manager::use_array_stores(false);
        config::set('auth.model', null);
        $this->live_drop();
    }

    #[DataProvider('live_drivers')]
    public function test_roles_on_the_published_tables(string $driver): void
    {
        $this->live_connect($driver, 'roles');

        $migration = require dirname(__DIR__, 2) . '/stubs/database/migrations/create_roles_tables.php';
        $migration->up();

        schema::create('live_rl_users', function (blueprint $table) {
            $table->id();
            $table->string('name');
        });
        schema::create('live_rl_partners', function (blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
        });

        config::set('auth.model', live_rl_user::class);

        $this->pdo->exec("INSERT INTO live_rl_users (name) VALUES ('Marina Supervisora'), ('Paulo Vendedor')");
        $this->pdo->exec("INSERT INTO live_rl_partners (id, name) VALUES ('7f1c4a2e-1111-4222-8333-944455556666', 'Parceiro Atacado')");

        $supervisor = role::create(['name' => 'supervisor-vendas', 'description' => 'Supervisor de vendas']);
        $supervisor->give_permission('invoice.approve', 'customer.*');

        $marina = live_rl_user::query()->where('name', 'Marina Supervisora')->first();
        $paulo  = live_rl_user::query()->where('name', 'Paulo Vendedor')->first();
        $partner = live_rl_partner::query()->first();

        $marina->assign_role('supervisor-vendas');
        $partner->assign_role($supervisor);

        $this->assertTrue(permissions::check($marina, 'invoice.approve'));
        $this->assertTrue(permissions::check($marina, 'customer.delete'));
        $this->assertFalse(permissions::check($paulo, 'invoice.approve'));
        $this->assertTrue(permissions::check($partner, 'invoice.approve'), 'usuário com chave UUID');
        $this->assertSame(['customer.*', 'invoice.approve'], $marina->role_permissions());
        $this->assertSame(['supervisor-vendas'], $marina->role_names());

        // Closure vence.
        permissions::define(['invoice.approve' => fn (object $user) => false]);
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));
        permissions::flush();

        // Índice único: o mesmo nome de papel duas vezes é recusado pelo banco.
        try {
            role::create(['name' => 'supervisor-vendas']);
            $this->fail('nome de papel repetido');
        } catch (\PDOException | \RuntimeException $e) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(['invoice.approve'], roles::permission_names());
        $this->assertSame(['customer.*' => ['supervisor-vendas'], 'invoice.approve' => ['supervisor-vendas']], roles::permission_roles());
        $this->assertTrue(roles::tables_exist());

        $supervisor->sync_permissions(['order.discount']);
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));
        $this->assertTrue(permissions::check($partner, 'order.discount'));

        $supervisor->delete();
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM role_user')->fetchColumn());
        $this->assertFalse(permissions::check($marina, 'order.discount'));

        $migration->down();
        $this->assertFalse(roles::tables_exist());
    }
}

class live_rl_user extends model
{
    use has_roles;

    protected string $table = 'live_rl_users';
    protected bool $timestamps = false;
}

class live_rl_partner extends model
{
    use has_roles;
    use \MUCRM\engine\eloquent\concerns\has_uuids;

    protected string $table = 'live_rl_partners';
    protected bool $timestamps = false;
}
