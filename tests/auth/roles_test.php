<?php

namespace MUCRM\Tests\auth;

use MUCRM\engine\auth\has_roles;
use MUCRM\engine\auth\permissions;
use MUCRM\engine\auth\role;
use MUCRM\engine\auth\roles;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\support\request;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

/**
 * Item 18: papéis no banco (role, has_roles, roles) e a ordem com as closures do
 * app/permissions.php.
 */
class roles_test extends TestCase
{
    private fake_pdo $pdo;

    protected function setUp(): void
    {
        $this->pdo = new fake_pdo('mysql');
        container::set('db', connection::swap_for_test($this->pdo));
        cache_manager::use_array_stores(true);
        model::flush_morph_map();
        model::flush_model_cache();
        permissions::flush();
        request::forget_current();

        config::set('auth.model', rl_user::class);
        config::set('auth.roles_cache_minutes', null);

        self::create_tables($this->pdo);

        $this->pdo->exec("INSERT INTO rl_users (id, name) VALUES (1, 'Marina Supervisora'), (2, 'Paulo Vendedor'), (3, 'Ana Diretora')");
        $this->pdo->exec("INSERT INTO rl_admins (id, name) VALUES (1, 'Admin do portal')");
    }

    protected function tearDown(): void
    {
        permissions::flush();
        request::forget_current();
        cache_manager::use_array_stores(false);
        model::flush_morph_map();
        connection::flush();
        config::set('auth.model', null);
        config::set('auth.roles_cache_minutes', null);
    }

    public static function create_tables(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT UNIQUE, description TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)');
        $pdo->exec('CREATE TABLE permission_role (id INTEGER PRIMARY KEY AUTOINCREMENT, role_id INTEGER, permission TEXT, UNIQUE (role_id, permission))');
        $pdo->exec('CREATE TABLE role_user (id INTEGER PRIMARY KEY AUTOINCREMENT, role_id INTEGER, user_type TEXT, user_id TEXT, created_at TEXT NULL, UNIQUE (role_id, user_type, user_id))');
        $pdo->exec('CREATE TABLE rl_users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE rl_admins (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE rl_plain_users (id INTEGER PRIMARY KEY, name TEXT)');
    }

    private function user(int $id): rl_user
    {
        return rl_user::query()->find($id);
    }

    private function supervisor(): role
    {
        return role::create(['name' => 'supervisor-vendas', 'description' => 'Supervisor de vendas']);
    }

    // ─── O pronto da seção 18 ───────────────────────────────────────────────

    public function test_role_created_by_the_admin_grants_without_deploy_and_a_closure_can_still_deny(): void
    {
        $supervisor = $this->supervisor();
        $supervisor->give_permission('invoice.approve');

        $marina = $this->user(1);
        $marina->assign_role('supervisor-vendas');

        $this->assertTrue(permissions::check($marina, 'invoice.approve'), 'o papel libera, sem closure');
        $this->assertFalse(permissions::check($this->user(2), 'invoice.approve'), 'quem não tem o papel não pode');
        $this->assertFalse(permissions::check(null, 'invoice.approve'), 'visitante não pode');

        // A closure do app/permissions.php vence o papel: aqui ela nega.
        permissions::define(['invoice.approve' => fn (object $user) => false]);
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));

        // E também pode liberar quem não tem o papel.
        permissions::define(['invoice.approve' => fn (object $user) => $user->name === 'Paulo Vendedor']);
        $this->assertTrue(permissions::check($this->user(2), 'invoice.approve'));
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));
    }

    public function test_star_closure_runs_before_the_roles(): void
    {
        $this->supervisor()->give_permission('invoice.approve');
        $marina = $this->user(1);
        $marina->assign_role('supervisor-vendas');

        // '*' nega: nem o papel passa.
        permissions::define(['*' => fn (object $user, string $ability) => $ability === 'invoice.approve' ? false : null]);
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));

        // '*' libera (super admin): sem papel nenhum.
        permissions::flush();
        permissions::define(['*' => fn (object $user) => $user->name === 'Ana Diretora' ? true : null]);
        $this->assertTrue(permissions::check($this->user(3), 'report.export'));

        // '*' devolve null: segue para o papel.
        $this->assertTrue(permissions::check($marina, 'invoice.approve'));
        $this->assertFalse(permissions::check($marina, 'report.export'));

        // '*' de módulo também vem antes.
        permissions::define(['invoice.*' => fn (object $user) => false]);
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));
    }

    // ─── Grupos de permissão ─────────────────────────────────────────────────

    public function test_groups_and_full_access(): void
    {
        $this->assertTrue(roles::grants('invoice.*', 'invoice.approve'));
        $this->assertTrue(roles::grants('invoice.*', 'invoice.item.edit'));
        $this->assertFalse(roles::grants('invoice.*', 'invoices.view'), 'prefixo parecido não conta');
        $this->assertFalse(roles::grants('invoice.*', 'invoice'));
        $this->assertTrue(roles::grants('blog.post.*', 'blog.post.edit'));
        $this->assertFalse(roles::grants('blog.post.*', 'blog.comment.edit'));
        $this->assertTrue(roles::grants('*', 'qualquer.coisa'));
        $this->assertFalse(roles::grants('invoice.view', 'invoice.approve'));

        $financeiro = role::create(['name' => 'financeiro']);
        $financeiro->give_permission('invoice.*');
        $diretoria = role::create(['name' => 'diretoria']);
        $diretoria->give_permission('*');

        $paulo = $this->user(2);
        $paulo->assign_role($financeiro);
        $ana = $this->user(3);
        $ana->assign_role('diretoria');

        $this->assertTrue(permissions::check($paulo, 'invoice.cancel'));
        $this->assertFalse(permissions::check($paulo, 'customer.delete'));
        $this->assertTrue(permissions::check($ana, 'customer.delete'));
        $this->assertTrue($financeiro->grants('invoice.cancel'));
        $this->assertFalse($financeiro->grants('customer.view'));
    }

    // ─── Papel e usuário ────────────────────────────────────────────────────

    public function test_role_permissions_give_revoke_and_sync(): void
    {
        $role = $this->supervisor();
        $role->give_permission('invoice.approve', 'customer.view', 'invoice.approve');

        $this->assertSame(['customer.view', 'invoice.approve'], $role->permission_names());

        $role->give_permission('customer.view');
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM permission_role')->fetchColumn(), 'sem duplicar');

        $role->revoke_permission('customer.view', 'nao.tinha');
        $this->assertSame(['invoice.approve'], $role->permission_names());

        $role->sync_permissions(['invoice.view', 'invoice.approve', 'order.*']);
        $this->assertSame(['invoice.approve', 'invoice.view', 'order.*'], $role->permission_names());

        $role->sync_permissions([]);
        $this->assertSame([], $role->permission_names());

        $this->assertSame((string) $role->id, (string) role::named('supervisor-vendas')->id);
        $this->assertNull(role::named('nao-existe'));
    }

    public function test_invalid_permission_names_are_refused(): void
    {
        $role = $this->supervisor();

        foreach (['', 'invoice approve', 'invoice.*.edit', '*.invoice', "invoice'; DROP", str_repeat('a', 151), 'invoice.'] as $bad) {
            try {
                $role->give_permission($bad);
                $this->fail("[{$bad}] não podia ser aceita");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Permissão inválida', $e->getMessage());
            }
        }

        // sync confere tudo antes de mexer.
        $role->give_permission('invoice.view');

        try {
            $role->sync_permissions(['invoice.approve', 'errado demais']);
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame(['invoice.view'], $role->permission_names());

        foreach (['invoice.approve', 'customer.*', '*', 'sales-team:report.export', 'a_b.c_d'] as $good) {
            roles::assert_valid_name($good);
        }

        $this->addToAssertionCount(1);
    }

    public function test_user_roles_assign_remove_sync_and_has_role(): void
    {
        $this->supervisor();
        role::create(['name' => 'financeiro']);
        role::create(['name' => 'diretoria']);

        $marina = $this->user(1);
        $marina->assign_role('supervisor-vendas', 'financeiro', 'financeiro');
        $marina->assign_role('supervisor-vendas');

        $this->assertSame(['financeiro', 'supervisor-vendas'], $marina->role_names());
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM role_user')->fetchColumn());
        $this->assertTrue($marina->has_role('financeiro'));
        $this->assertTrue($marina->has_role(['diretoria', 'financeiro']));
        $this->assertFalse($marina->has_role('diretoria'));
        $this->assertContainsOnlyInstancesOf(role::class, $marina->roles());

        $marina->remove_role('financeiro', 'nao-existe');
        $this->assertSame(['supervisor-vendas'], $marina->role_names());

        $marina->sync_roles(['diretoria', 'financeiro']);
        $this->assertSame(['diretoria', 'financeiro'], $marina->role_names());

        // Nome errado no sync: nada muda.
        try {
            $marina->sync_roles(['diretoria', 'papel-inexistente']);
            $this->fail('papel inexistente');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Papel não encontrado: [papel-inexistente]', $e->getMessage());
        }

        $this->assertSame(['diretoria', 'financeiro'], $marina->role_names());

        $marina->sync_roles([]);
        $this->assertSame([], $marina->role_names());
        $this->assertSame([], $marina->roles());
    }

    public function test_unknown_role_and_unsaved_user(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->user(1)->assign_role('nao-existe');
    }

    public function test_unsaved_user_cannot_get_roles(): void
    {
        $this->supervisor();

        $this->expectException(\LogicException::class);
        (new rl_user())->assign_role('supervisor-vendas');
    }

    public function test_deleting_a_role_removes_it_from_users(): void
    {
        $role = $this->supervisor();
        $role->give_permission('invoice.approve');
        $marina = $this->user(1);
        $marina->assign_role($role);

        $this->assertTrue(permissions::check($marina, 'invoice.approve'));

        $role->delete();

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM role_user')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM permission_role')->fetchColumn());
        $this->assertFalse(permissions::check($marina, 'invoice.approve'), 'o cache foi limpo');
        $this->assertSame([], $marina->role_names());
    }

    public function test_other_guard_model_has_its_own_roles(): void
    {
        $this->supervisor()->give_permission('invoice.approve');
        model::morph_map(['admin' => rl_admin::class]);

        $admin = rl_admin::query()->find(1);
        $admin->assign_role('supervisor-vendas');

        $this->assertSame('admin', $this->pdo->query('SELECT user_type FROM role_user')->fetchColumn());
        $this->assertTrue(permissions::check($admin, 'invoice.approve'));
        $this->assertFalse(permissions::check($this->user(1), 'invoice.approve'), 'mesmo id, outro tipo');
    }

    // ─── Cache ──────────────────────────────────────────────────────────────

    public function test_permissions_are_cached_per_user_and_any_change_clears_them(): void
    {
        $role = $this->supervisor();
        $role->give_permission('invoice.approve');
        $marina = $this->user(1);
        $marina->assign_role($role);

        $this->assertTrue(permissions::check($marina, 'invoice.approve'));

        $this->pdo->reset_statements();
        for ($i = 0; $i < 20; $i++) {
            permissions::check($marina, 'invoice.approve');
            permissions::check($marina, 'customer.view');
        }
        $this->assertSame(0, $this->pdo->reset_statements(), 'do cache: nenhuma consulta');

        // Mudança feita por fora (outro processo do admin): o cache segura até limpar.
        $this->pdo->exec("INSERT INTO permission_role (role_id, permission) VALUES ({$role->id}, 'customer.view')");
        $this->assertFalse(permissions::check($marina, 'customer.view'));
        roles::flush_cache();
        $this->assertTrue(permissions::check($marina, 'customer.view'));

        // Pelo model: limpa na hora.
        $role->revoke_permission('invoice.approve');
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));

        $role->give_permission('invoice.approve');
        $this->assertTrue(permissions::check($marina, 'invoice.approve'));

        $marina->remove_role($role);
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));

        $marina->assign_role($role);
        $this->assertTrue(permissions::check($marina, 'invoice.approve'));

        $marina->sync_roles([]);
        $this->assertFalse(permissions::check($marina, 'invoice.approve'));

        $this->assertSame([], $marina->role_permissions());
    }

    public function test_cache_lives_in_the_store_shared_between_requests(): void
    {
        $this->supervisor()->give_permission('invoice.approve');
        $this->user(1)->assign_role('supervisor-vendas');

        permissions::check($this->user(1), 'invoice.approve');

        // Outra requisição: permissões recarregadas, mesmo store.
        permissions::flush();
        model::flush_model_cache();
        $this->pdo->reset_statements();

        $this->assertTrue(permissions::check($this->user(1), 'invoice.approve'));

        $roleQueries = array_filter($this->pdo->statements, static fn (string $sql): bool => str_contains($sql, 'permission_role'));
        $this->assertSame([], array_values($roleQueries), 'veio do store, não do banco');
    }

    // ─── Sem a trait: como antes ────────────────────────────────────────────

    public function test_model_without_has_roles_keeps_the_old_behavior(): void
    {
        config::set('auth.model', rl_plain_user::class);
        $this->pdo->exec("INSERT INTO rl_plain_users (id, name) VALUES (1, 'Sem papéis')");

        $plain = rl_plain_user::query()->find(1);

        $this->assertFalse(roles::in_use($plain));
        $this->assertFalse(roles::in_use(null));
        $this->assertFalse(permissions::check($plain, 'invoice.approve'));
        $this->assertNull(permissions::source('invoice.approve'));

        $this->pdo->reset_statements();
        permissions::check($plain, 'invoice.approve');
        $this->assertSame(0, $this->pdo->reset_statements(), 'nem consulta as tabelas de papéis');
    }

    public function test_source_and_current_user_props(): void
    {
        $this->supervisor()->give_permission('invoice.approve', 'invoice.*');
        $marina = $this->user(1);
        $marina->assign_role('supervisor-vendas');

        permissions::define(['catalog.view' => fn (?object $user) => true]);

        $this->assertSame('closure', permissions::source('catalog.view'));
        $this->assertSame('papéis', permissions::source('invoice.approve'));
        $this->assertNull(permissions::source('invoice.*'));

        request::current()->set_user($marina);

        $can = permissions::for_current_user();
        $this->assertTrue($can['catalog.view']);
        $this->assertTrue($can['invoice.approve'], 'o page.props.can do Inertia inclui as permissões dos papéis');
        $this->assertArrayNotHasKey('invoice.*', $can, 'grupo não vira prop');

        $this->assertSame(['invoice.approve'], roles::permission_names());
        $this->assertSame(['invoice.*' => ['supervisor-vendas'], 'invoice.approve' => ['supervisor-vendas']], roles::permission_roles());
        $this->assertTrue(roles::tables_exist());

        $this->pdo->exec('DROP TABLE permission_role');
        $this->assertFalse(roles::tables_exist());
    }

    public function test_renaming_a_role_clears_the_cache(): void
    {
        $role   = $this->supervisor();
        $marina = $this->user(1);
        $marina->assign_role($role);

        $this->assertTrue($marina->has_role('supervisor-vendas'));

        $role->name = 'supervisor-comercial';
        $role->save();

        $this->assertTrue($marina->has_role('supervisor-comercial'));
        $this->assertFalse($marina->has_role('supervisor-vendas'));
    }
}

class rl_user extends model
{
    use has_roles;

    protected string $table = 'rl_users';
    protected bool $timestamps = false;
}

class rl_admin extends model
{
    use has_roles;

    protected string $table = 'rl_admins';
    protected bool $timestamps = false;
}

class rl_plain_user extends model
{
    protected string $table = 'rl_plain_users';
    protected bool $timestamps = false;
}
