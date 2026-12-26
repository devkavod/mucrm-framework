<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\inertia\{manager, response};

class response_test extends inertia_case
{
    protected function setUp(): void
    {
        parent::setUp();

        // Aqui só a mecânica da resposta; as props padrão estão em shared_props_test.
        inertia()->forget('errors', 'auth', 'app', 'can');
    }

    public function test_first_visit_page_object(): void
    {
        $this->request([], 'GET', '/app/users?page=2');

        inertia()->share('app', fn () => ['name' => 'MUCRM']);

        $page = inertia('users/Index', [
            'users'    => fn () => ['ana', 'bia'],
            'filters'  => ['nested' => fn () => 'resolvido'],
            'optional' => inertia()->optional(fn () => 'nunca na primeira visita'),
            'stats'    => inertia()->defer(fn () => [1, 2]),
            'chart'    => inertia()->defer(fn () => [3], 'charts'),
            'feed'     => inertia()->merge(fn () => ['post']),
            'tree'     => inertia()->deep_merge(['a' => ['b' => 1]]),
        ])->to_page();

        $this->assertSame('users/Index', $page['component']);
        $this->assertSame('/app/users?page=2', $page['url']);
        $this->assertSame(['name' => 'MUCRM'], $page['props']['app']);
        $this->assertSame(['ana', 'bia'], $page['props']['users']);
        $this->assertSame(['nested' => 'resolvido'], $page['props']['filters']);
        $this->assertSame(['post'], $page['props']['feed']);
        $this->assertArrayNotHasKey('optional', $page['props']);
        $this->assertArrayNotHasKey('stats', $page['props']);
        $this->assertSame(['default' => ['stats'], 'charts' => ['chart']], $page['deferredProps']);
        $this->assertSame(['feed'], $page['mergeProps']);
        $this->assertSame(['tree'], $page['deepMergeProps']);
        $this->assertSame(['app', 'locale', 'fallbackLocale'], $page['sharedProps']);
        $this->assertSame([], $page['flash']);
        $this->assertFalse($page['clearHistory']);
        $this->assertFalse($page['encryptHistory']);
        $this->assertSame('', $page['version']);
    }

    public function test_partial_reload_only(): void
    {
        $this->request([
            'X-Inertia'                   => 'true',
            'X-Inertia-Partial-Component' => 'Dashboard',
            'X-Inertia-Partial-Data'      => 'stats, optional',
        ]);

        $calls = 0;

        inertia()->share('errors', inertia()->always(fn () => ['email' => 'Obrigatório']));

        $page = inertia('Dashboard', [
            'users'    => function () use (&$calls) {
                $calls++;

                return [];
            },
            'stats'    => inertia()->defer(fn () => ['total' => 3]),
            'optional' => inertia()->optional(fn () => 'pedido'),
        ])->to_page();

        $this->assertSame(['stats', 'optional', 'errors'], array_keys($page['props']));
        $this->assertSame(['total' => 3], $page['props']['stats']);
        $this->assertSame('pedido', $page['props']['optional']);
        $this->assertSame(0, $calls, 'Props fora do partial reload não são calculadas.');
        $this->assertArrayNotHasKey('deferredProps', $page);
    }

    public function test_partial_reload_except(): void
    {
        $this->request([
            'X-Inertia'                   => 'true',
            'X-Inertia-Partial-Component' => 'Dashboard',
            'X-Inertia-Partial-Except'    => 'users',
        ]);

        $page = inertia('Dashboard', ['users' => [1], 'posts' => [2]])->to_page();

        $this->assertSame(['locale' => 'pt_BR', 'fallbackLocale' => 'pt_BR', 'posts' => [2]], $page['props']);
    }

    public function test_partial_reload_reaches_inside_a_prop(): void
    {
        $visit = fn (string $header, string $value) => $this->request([
            'X-Inertia'                   => 'true',
            'X-Inertia-Partial-Component' => 'Pedido',
            $header                       => $value,
        ]);

        $props = [
            'order' => fn () => ['id' => 7, 'customer' => fn () => ['name' => 'Ana', 'phone' => '11'], 'items' => [1, 2]],
            'stats' => [3],
        ];

        $visit('X-Inertia-Partial-Data', 'order.customer.name,order.id,nada.x');
        $page = inertia('Pedido', $props)->to_page();
        $this->assertSame(['customer' => ['name' => 'Ana'], 'id' => 7], $page['props']['order']);
        $this->assertArrayNotHasKey('stats', $page['props']);
        $this->assertArrayNotHasKey('nada', $page['props']);

        // A prop inteira ganha do pedaço.
        $visit('X-Inertia-Partial-Data', 'order,order.id');
        $this->assertSame([1, 2], inertia('Pedido', $props)->to_page()['props']['order']['items']);

        unset($_SERVER['HTTP_X_INERTIA_PARTIAL_DATA']);
        $visit('X-Inertia-Partial-Except', 'order.customer.phone,stats');
        $page = inertia('Pedido', $props)->to_page();
        $this->assertSame(['id' => 7, 'customer' => ['name' => 'Ana'], 'items' => [1, 2]], $page['props']['order']);
        $this->assertArrayNotHasKey('stats', $page['props']);
    }

    public function test_vary_is_added_to_the_one_from_cors(): void
    {
        $this->request(['X-Inertia' => 'true']);
        \MUCRM\engine\http\headers::capture();
        \MUCRM\engine\http\headers::set('Vary: Origin');
        ob_start();

        try {
            inertia('users/Index', [])->send();
            $vary = array_values(array_filter(\MUCRM\engine\http\headers::all(), static fn (string $line): bool => str_starts_with($line, 'Vary:')));
        } finally {
            ob_end_clean();
            \MUCRM\engine\http\headers::release();
        }

        $this->assertSame(['Vary: Origin', 'Vary: X-Inertia'], $vary);
    }

    public function test_partial_reload_of_another_component_sends_everything(): void
    {
        $this->request([
            'X-Inertia'                   => 'true',
            'X-Inertia-Partial-Component' => 'Outra',
            'X-Inertia-Partial-Data'      => 'users',
        ]);

        $page = inertia('Dashboard', ['users' => [1], 'posts' => [2]])->to_page();

        $this->assertSame(['locale' => 'pt_BR', 'fallbackLocale' => 'pt_BR', 'users' => [1], 'posts' => [2]], $page['props']);
    }

    public function test_reset_header_removes_merge_prop(): void
    {
        $this->request(['X-Inertia' => 'true', 'X-Inertia-Reset' => 'feed']);

        $page = inertia('Feed', ['feed' => inertia()->merge([1])])->to_page();

        $this->assertArrayNotHasKey('mergeProps', $page);
        $this->assertSame([1], $page['props']['feed']);
    }

    public function test_error_bag_wraps_errors(): void
    {
        $this->request(['X-Inertia' => 'true', 'X-Inertia-Error-Bag' => 'login']);

        $page = inertia('Login', ['errors' => ['email' => 'Inválido']])->to_page();

        $this->assertSame(['login' => ['email' => 'Inválido']], $page['props']['errors']);
    }

    public function test_flash_is_consumed_once(): void
    {
        inertia()->flash('toast', ['text' => 'Salvo']);
        request()->message('Servidor criado.', 'success');

        $first  = inertia('Home')->to_page();
        $second = inertia('Home')->to_page();

        $this->assertSame(['toast' => ['text' => 'Salvo'], 'success' => 'Servidor criado.'], $first['flash']);
        $this->assertSame([], $second['flash']);
    }

    public function test_clear_history_and_encrypt_history(): void
    {
        inertia()->clear_history();
        \MUCRM\engine\core\config::set('inertia.history.encrypt', true);

        $first  = inertia('Home')->encrypt_history()->to_page();
        $second = inertia('Home')->to_page();

        $this->assertTrue($first['clearHistory']);
        $this->assertTrue($first['encryptHistory']);
        $this->assertFalse($second['clearHistory']);
        $this->assertFalse($second['encryptHistory']);
    }

    public function test_send_json_for_inertia_visit(): void
    {
        $this->request(['X-Inertia' => 'true'], 'GET', '/app/');

        ob_start();
        inertia('Home')->send();
        $json = (string) ob_get_clean();

        $page = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('Home', $page->component);
        $this->assertEquals((object) ['locale' => 'pt_BR', 'fallbackLocale' => 'pt_BR'], $page->props);
        $this->assertEquals(new \stdClass(), $page->flash);
    }

    public function test_send_html_renders_root_view_with_page_script(): void
    {
        $this->project_file('themes/default/app.mucrm.php', '<html><head><?= $title ?></head><body><?= inertia_root() ?></body></html>');

        ob_start();
        inertia('Home', ['html' => '</script><script>alert(1)</script>'])->with_view_data('title', 'T')->send();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('<head>T</head>', $html);
        $this->assertMatchesRegularExpression('#<div id="app" data-mucrm="[^"]*"></div>#', $html);
        $this->assertStringNotContainsString('window.MUCRM', $html);
        $this->assertStringNotContainsString('"routes"', $html);
        $this->assertStringNotContainsString('&quot;routes&quot;', $html);
        $this->assertSame(1, substr_count($html, '</script>'), 'O JSON não pode fechar o <script>.');
        $this->assertMatchesRegularExpression('#<script data-page="app" type="application/json">(.+)</script>#', $html);

        preg_match('#<script data-page="app" type="application/json">(.+)</script>#', $html, $match);
        $page = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('</script><script>alert(1)</script>', $page['props']['html']);
    }

    public function test_inertia_root_outside_root_view_fails(): void
    {
        $this->expectException(\RuntimeException::class);

        inertia_root();
    }

    public function test_helpers(): void
    {
        $this->assertInstanceOf(manager::class, inertia());
        $this->assertInstanceOf(response::class, inertia('Home'));
        $this->assertSame('Home', inertia('Home')->component());
    }
}

