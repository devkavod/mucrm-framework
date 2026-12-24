<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\core\config;
use MUCRM\engine\support\auth\auth;

/**
 * O Inertia sem middleware nenhum: props padrão, share() de qualquer lugar,
 * chaves com ponto e configuração por config/inertia.php.
 */
class shared_props_test extends inertia_case
{
    protected function tearDown(): void
    {
        config::set('app.server.name', null);
        (new \ReflectionProperty(auth::class, 'cachedUsers'))->setValue(null, []);

        parent::tearDown();
    }

    public function test_every_page_gets_errors_auth_and_app_without_setup(): void
    {
        config::set('app.server.name', 'Acme');
        $_SESSION['__flash_errors'] = ['email' => ['Obrigatório.', 'Outro']];

        $page = inertia('Home')->to_page();

        $this->assertSame(['email' => 'Obrigatório.'], $page['props']['errors']);
        $this->assertSame(['user' => null], $page['props']['auth']);
        $this->assertSame(['name' => 'Acme'], $page['props']['app']);
        $this->assertSame(['errors', 'auth', 'app', 'can', 'locale', 'fallbackLocale'], $page['sharedProps']);

        $this->assertEquals(new \stdClass(), inertia('Home')->to_page()['props']['errors']);
    }

    public function test_auth_lists_each_logged_guard(): void
    {
        $this->login('admin', (object) ['id' => 7, 'name' => 'Ana']);

        $page = inertia('Home')->to_page();

        $this->assertSame(['user' => null, 'admin' => ['id' => 7, 'name' => 'Ana']], $page['props']['auth']);

        auth::logout('admin');

        $this->assertSame([], auth::guards());
        $this->assertSame(['user' => null], inertia('Home')->to_page()['props']['auth']);
    }

    public function test_shared_from_config_file(): void
    {
        $calls = 0;

        config::set('inertia.shared', [
            'store' => ['name' => 'Loja'],
            'menu'  => function () use (&$calls) {
                $calls++;

                return ['Celulares'];
            },
        ]);

        try {
            $this->assertSame(0, $calls, 'fn () => só roda quando a página é montada.');

            // share() na hora vence o config.
            inertia()->share('store', ['name' => 'Outra']);

            $page = inertia('Home')->to_page();

            $this->assertSame(['name' => 'Outra'], $page['props']['store']);
            $this->assertSame(['Celulares'], $page['props']['menu']);
            $this->assertSame(1, $calls);
            $this->assertSame(['errors', 'auth', 'app', 'can', 'locale', 'fallbackLocale', 'store', 'menu'], $page['sharedProps']);
        } finally {
            config::set('inertia.shared', null);
        }
    }

    public function test_share_from_anywhere_with_dot_keys(): void
    {
        $this->login('admin', (object) ['id' => 7, 'name' => 'Ana']);

        // Ex.: o middleware do painel acrescenta dados dentro de auth.
        inertia()->share('auth.permissions', fn () => ['customers.edit']);
        inertia()->share(['stats.customers' => 3, 'stats.online' => fn () => 120, 'menu' => ['Home']]);

        $page = inertia('Home', ['title' => 'Início'])->to_page();

        $this->assertSame(
            ['user' => null, 'admin' => ['id' => 7, 'name' => 'Ana'], 'permissions' => ['customers.edit']],
            $page['props']['auth']
        );
        $this->assertSame(['customers' => 3, 'online' => 120], $page['props']['stats']);
        $this->assertSame(['Home'], $page['props']['menu']);
        $this->assertSame('Início', $page['props']['title']);
        $this->assertSame(['errors', 'auth', 'app', 'can', 'locale', 'fallbackLocale', 'menu', 'stats'], $page['sharedProps']);
    }

    public function test_app_can_replace_or_forget_defaults(): void
    {
        inertia()->share('app', ['name' => 'Outro', 'version' => '1.0']);
        inertia()->forget('auth');

        $page = inertia('Home')->to_page();

        $this->assertSame(['name' => 'Outro', 'version' => '1.0'], $page['props']['app']);
        $this->assertArrayNotHasKey('auth', $page['props']);

        inertia()->share('auth', ['guest' => true]);

        $this->assertSame(['guest' => true], inertia('Home')->to_page()['props']['auth']);
    }

    public function test_root_view_comes_from_config_and_version_from_the_manifest(): void
    {
        config::set('inertia', ['root_view' => 'painel', 'version' => 'v9']);

        $this->assertSame('painel', inertia()->get_root_view());
        $this->assertSame((string) \MUCRM\engine\support\vite::manifest_hash(), inertia()->get_version());

        inertia()->set_root_view('outra');

        $this->assertSame('outra', inertia()->get_root_view());
    }

    public function test_version_conflict_only_on_inertia_get(): void
    {
        $current = inertia()->get_version();

        $this->request(['X-Inertia' => 'true', 'X-Inertia-Version' => 'antigo']);
        $this->assertTrue(inertia()->version_conflict());

        $this->request(['X-Inertia' => 'true', 'X-Inertia-Version' => $current]);
        $this->assertFalse(inertia()->version_conflict());

        $this->request(['X-Inertia' => 'true', 'X-Inertia-Version' => 'antigo'], 'POST');
        $this->assertFalse(inertia()->version_conflict());

        unset($_SERVER['HTTP_X_INERTIA']);
        $this->request([], 'GET', '/clientes?page=2');
        $this->assertFalse(inertia()->version_conflict());
        $this->assertSame('http://127.0.0.1/clientes?page=2', \MUCRM\engine\inertia\manager::full_url());
    }

    private function login(string $guard, object $user): void
    {
        $_SESSION[$guard . '_id']   = $user->id;
        $_SESSION['__auth_guards'] = [$guard];

        $cached         = new \ReflectionProperty(auth::class, 'cachedUsers');
        $users          = (array) $cached->getValue();
        $users[$guard]  = $user;
        $cached->setValue(null, $users);
    }
}
