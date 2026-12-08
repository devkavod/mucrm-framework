<?php

namespace MUCRM\Tests\auth;

use MUCRM\engine\auth\permissions;
use MUCRM\engine\core\kernel;
use MUCRM\engine\http\middleware\{authorize, middleware_registry};
use MUCRM\engine\support\auth\auth;
use PHPUnit\Framework\TestCase;

/**
 * app/permissions.php, can()/cannot(), middleware can: e o prop can do Inertia.
 */
class permissions_test extends TestCase
{
    private array $session = [];

    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? [];
        $_SESSION      = [];

        $this->write('app/permissions.php', <<<'PHP'
<?php
return [
    'admin.access'   => fn (object $user) => $user->role === 'admin',
    'product.edit'   => fn (object $user, object $product) => $user->role === 'admin' || $product->user_id === $user->id,
    'catalog.view'   => fn (?object $user) => true,
    'reports.view'   => fn (object $user) => $user->role === 'admin',
];
PHP);

        $this->write('app/modules/pm_blog/permissions.php', <<<'PHP'
<?php
return [
    'post.publish' => fn (object $user) => $user->role === 'editor',
    // O app/permissions.php vence o do módulo.
    'reports.view' => fn (object $user) => true,
];
PHP);

        permissions::flush();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }

        $this->set_cached_users([]);
        $_SESSION = $this->session;
        permissions::flush();
    }

    public function test_check_for_a_given_user(): void
    {
        $admin = (object) ['id' => 1, 'role' => 'admin'];
        $ana   = (object) ['id' => 2, 'role' => 'user'];
        $mine  = (object) ['user_id' => 2];

        $this->assertTrue(permissions::check($admin, 'admin.access'));
        $this->assertFalse(permissions::check($ana, 'admin.access'));
        $this->assertTrue(permissions::check($ana, 'product.edit', $mine));
        $this->assertFalse(permissions::check($ana, 'product.edit', (object) ['user_id' => 9]));
    }

    public function test_guests_only_pass_nullable_permissions(): void
    {
        $this->assertFalse(can('admin.access'));
        $this->assertTrue(cannot('admin.access'));
        $this->assertTrue(can('catalog.view'));
    }

    public function test_can_uses_every_logged_guard(): void
    {
        $this->login('admin', (object) ['id' => 1, 'role' => 'admin']);

        $this->assertTrue(can('admin.access'));
        $this->assertTrue(can('product.edit', (object) ['user_id' => 50]));
    }

    public function test_module_files_are_loaded_and_app_wins(): void
    {
        $editor = (object) ['id' => 3, 'role' => 'editor'];

        $this->assertTrue(permissions::check($editor, 'post.publish'));
        $this->assertFalse(permissions::check($editor, 'reports.view'), 'app/permissions.php vence o módulo.');
        $this->assertContains('post.publish', permissions::names());
    }

    public function test_unknown_permission_is_denied(): void
    {
        $this->assertFalse(permissions::check((object) ['role' => 'admin'], 'nao.existe'));
    }

    public function test_star_runs_before_everything(): void
    {
        permissions::define([
            '*' => fn ($user, string $ability) => ($user->role ?? null) === 'owner' ? true : null,
        ]);

        $owner = (object) ['id' => 9, 'role' => 'owner'];
        $ana   = (object) ['id' => 2, 'role' => 'user'];

        $this->assertTrue(permissions::check($owner, 'admin.access'));
        $this->assertTrue(permissions::check($owner, 'product.edit', (object) ['user_id' => 1]));
        $this->assertFalse(permissions::check($ana, 'admin.access'), 'null segue para a permissão.');
    }

    public function test_props_for_the_page_skip_permissions_that_need_a_model(): void
    {
        $this->login('admin', (object) ['id' => 1, 'role' => 'admin']);

        $can = permissions::for_current_user();

        $this->assertTrue($can['admin.access']);
        $this->assertTrue($can['catalog.view']);
        $this->assertFalse($can['post.publish']);
        $this->assertArrayNotHasKey('product.edit', $can);
    }

    public function test_inertia_page_receives_can(): void
    {
        $this->login('admin', (object) ['id' => 1, 'role' => 'admin']);

        $page = inertia('Home')->to_page();

        $this->assertTrue($page['props']['can']['admin.access']);
    }

    public function test_middleware_with_parameters(): void
    {
        $this->assertSame([authorize::class, ['product.edit']], middleware_registry::parse('can:product.edit'));
        $this->assertSame([authorize::class, []], middleware_registry::parse('can'));
        $this->assertSame(['x\\role', ['admin', 'staff']], middleware_registry::parse('x\\role:admin, staff'));
    }

    public function test_middleware_lets_allowed_users_through(): void
    {
        $this->login('admin', (object) ['id' => 1, 'role' => 'admin']);

        $this->assertTrue((new authorize())->handle('admin.access'));
    }

    public function test_closure_is_required(): void
    {
        $this->write('app/permissions.php', "<?php\nreturn ['x' => true];\n");
        permissions::flush();

        $this->expectException(\UnexpectedValueException::class);
        permissions::check(null, 'x');
    }

    private function login(string $guard, object $user): void
    {
        $_SESSION[$guard . '_id']  = $user->id;
        $_SESSION['__auth_guards'] = [$guard];

        $this->set_cached_users([$guard => $user]);
    }

    private function set_cached_users(array $users): void
    {
        (new \ReflectionProperty(auth::class, 'cachedUsers'))->setValue(null, $users);
    }

    private function write(string $relative, string $content): void
    {
        $path = kernel::base_path($relative);
        $dir  = dirname($path);
        $dirs = [];

        while (!is_dir($dir)) {
            $dirs[] = $dir;
            $dir    = dirname($dir);
        }

        foreach (array_reverse($dirs) as $new) {
            mkdir($new);
            $this->created[] = $new;
        }

        if (!is_file($path)) {
            $this->created[] = $path;
        }

        file_put_contents($path, $content);
    }
}
