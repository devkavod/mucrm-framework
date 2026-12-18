<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\auth\permissions;
use MUCRM\engine\auth\role;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\console\application;
use MUCRM\engine\console\permission_list_command;
use MUCRM\engine\console\publish_file_command;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container;
use MUCRM\Tests\auth\rl_plain_user;
use MUCRM\Tests\auth\rl_user;
use MUCRM\Tests\auth\roles_test;
use MUCRM\Tests\support\fake_pdo;

require_once dirname(__DIR__) . '/auth/roles_test.php';

/**
 * Item 18: publish:roles e o permission:list mostrando de onde vem cada permissão.
 */
class roles_commands_test extends console_case
{
    private fake_pdo $pdo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = new fake_pdo('mysql');
        container::set('db', connection::swap_for_test($this->pdo));
        roles_test::create_tables($this->pdo);
        cache_manager::use_array_stores(true);
        config::set('auth.model', rl_user::class);
        permissions::flush();

        $this->put('app/permissions.php', <<<'PHP'
<?php
return [
    'catalog.view'    => fn (?object $user) => true,
    'invoice.approve' => fn (object $user) => false,
];
PHP);
    }

    protected function tearDown(): void
    {
        permissions::flush();
        cache_manager::use_array_stores(false);
        connection::flush();
        config::set('auth.model', null);
        parent::tearDown();
    }

    public function test_permission_list_shows_closures_and_roles(): void
    {
        $supervisor = role::create(['name' => 'supervisor-vendas']);
        $supervisor->give_permission('invoice.approve', 'order.discount', 'customer.*');
        role::create(['name' => 'financeiro'])->give_permission('order.discount');

        [$code, $out] = $this->run_command(permission_list_command::class, 'permission:list');

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/catalog\.view\s+guest or user\s+app\/permissions\.php$/m', $out);
        $this->assertMatchesRegularExpression(
            '/invoice\.approve\s+user\s+app\/permissions\.php \(also in the database: supervisor-vendas; the closure wins\)$/m',
            $out
        );
        $this->assertMatchesRegularExpression('/order\.discount\s+user\s+database: financeiro, supervisor-vendas$/m', $out);
        $this->assertMatchesRegularExpression('/customer\.\*\s+permission group\s+database: supervisor-vendas$/m', $out);
        $this->assertStringContainsString('4 permissions.', $out);

        // Em ordem alfabética, misturando os dois.
        $this->assertLessThan(strpos($out, 'customer.*'), strpos($out, 'catalog.view'));
        $this->assertLessThan(strpos($out, 'order.discount'), strpos($out, 'invoice.approve'));

        [, $out] = $this->run_command(permission_list_command::class, 'permission:list', '--name=order.*');
        $this->assertStringContainsString('order.discount', $out);
        $this->assertStringNotContainsString('catalog.view', $out);
        $this->assertStringContainsString('1 permission.', $out);
    }

    public function test_permission_list_without_roles_is_unchanged(): void
    {
        config::set('auth.model', rl_plain_user::class);
        role::create(['name' => 'supervisor-vendas'])->give_permission('order.discount');

        [$code, $out] = $this->run_command(permission_list_command::class, 'permission:list');

        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('order.discount', $out, 'sem has_roles, o banco não entra');
        $this->assertStringNotContainsString('database', $out);
        $this->assertStringContainsString('2 permissions.', $out);
    }

    public function test_permission_list_with_has_roles_but_without_the_tables(): void
    {
        $this->pdo->exec('DROP TABLE permission_role');

        [$code, $out] = $this->run_command(permission_list_command::class, 'permission:list');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('2 permissions.', $out);
    }

    public function test_publish_roles_creates_the_migration_once(): void
    {
        [$code, $out] = $this->run_command(publish_file_command::class, 'publish:roles');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('#created  database/migrations/\d{4}_\d{2}_\d{2}_\d{6}_create_roles_tables\.php#', $out);

        $files = glob(base_path('database/migrations') . '/*_create_roles_tables.php');
        $this->assertCount(1, $files);

        $contents = (string) file_get_contents($files[0]);
        foreach (["'roles'", "'permission_role'", "'role_user'"] as $table) {
            $this->assertStringContainsString("schema::create_if_not_exists({$table}", $contents);
        }

        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($files[0]) . ' 2>&1', $lines, $lint);
        $this->assertSame(0, $lint, implode("\n", $lines));

        [$code, $out] = $this->run_command(publish_file_command::class, 'publish:roles');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('already has the migration', $out);

        $app = new application();
        $this->assertTrue($app->has('publish:roles'));
        $this->assertFalse($app->requires_boot('publish:roles'));
    }
}
