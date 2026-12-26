<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\eloquent\{container as eloquent_container, model, pagination};
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\engine\http\{headers, response_finished};
use MUCRM\engine\router\router;
use MUCRM\engine\support\{request, url_manager};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Do endereço ao handler: texto literal da rota, parâmetros opcionais, HEAD, 405 com
 * Allow, ordem do CSRF e como os valores da URL chegam aos parâmetros do handler.
 */
class router_dispatch_test extends TestCase
{
    private array $server = [];

    private mixed $previousRouter = null;

    protected function setUp(): void
    {
        $this->server         = $_SERVER;
        $this->previousRouter = eloquent_container::has('router') ? eloquent_container::get('router') : null;

        config::set('system.url', 'https://portal.empresa.com.br');
        url_manager::reset_cache();
        (new \ReflectionProperty(kernel::class, 'middleware'))->setValue(null, []);

        headers::capture();
        ob_start();
        kernel::in_process(true, ob_get_level());
        $_SESSION = [];
        $_POST    = [];
    }

    protected function tearDown(): void
    {
        kernel::in_process(false);
        headers::release();
        ob_end_clean();
        request::forget_current();

        $_SERVER  = $this->server;
        $_SESSION = [];
        $_POST    = [];
        config::set('system.url', null);
        url_manager::reset_cache();

        if ($this->previousRouter !== null) {
            eloquent_container::set('router', $this->previousRouter);
        }
    }

    public function test_literal_text_is_not_a_regular_expression(): void
    {
        $routes = static fn (router $router) => $router->get('/sitemap.xml', fn () => 'mapa');

        $this->assertSame('mapa', $this->visit('GET', '/sitemap.xml', $routes));
        $this->assertSame(404, $this->visit('GET', '/sitemapXxml', $routes));
        $this->assertSame('preço', $this->visit('GET', '/a+b(1)', static fn (router $router) => $router->get('/a+b(1)', fn () => 'preço')));
    }

    public function test_line_break_at_the_end_does_not_match(): void
    {
        $this->assertSame(404, $this->visit('GET', '/faturas/1%0A', static fn (router $router) => $router->get('/faturas/{id:number}', fn ($id) => $id)));
    }

    public function test_int_is_a_number(): void
    {
        $routes = static fn (router $router) => $router->get('/faturas/{id:int}', fn (int $id) => 'fatura ' . $id);

        $this->assertSame('fatura 42', $this->visit('GET', '/faturas/42', $routes));
        $this->assertSame(404, $this->visit('GET', '/faturas/abc', $routes));
    }

    #[DataProvider('optional_paths')]
    public function test_optional_parameter(string $route, string $path, string|int $expected): void
    {
        $this->assertSame($expected, $this->visit('GET', $path, static fn (router $router) => $router->get(
            $route,
            fn (?string $page = null) => 'página ' . var_export($page, true) . ' ' . json_encode(request()->route())
        )));
    }

    /** @return array<string, array{string, string, string|int}> */
    public static function optional_paths(): array
    {
        return [
            'com valor'          => ['/blog/{page?}', '/blog/2', "página '2' {\"page\":\"2\"}"],
            'sem valor'          => ['/blog/{page?}', '/blog', 'página NULL []'],
            'com tipo'           => ['/blog/{page:int?}', '/blog/2', "página '2' {\"page\":\"2\"}"],
            'tipo errado'        => ['/blog/{page:int?}', '/blog/abc', 404],
            'outro endereço'     => ['/blog/{page?}', '/blogs', 404],
            'só o opcional: /'   => ['/{page?}', '/', 'página NULL []'],
            'só o opcional: /ab' => ['/{page?}', '/ab', "página 'ab' {\"page\":\"ab\"}"],
        ];
    }

    public function test_optional_parameter_in_the_url(): void
    {
        $this->visit('GET', '/', static function (router $router): void {
            $router->get('/blog/{page?}', fn () => '')->name('blog');
        });

        $this->assertSame('https://portal.empresa.com.br/blog', url_manager::route('blog'));
        $this->assertSame('https://portal.empresa.com.br/blog?q=a', url_manager::route('blog', ['page' => null, 'q' => 'a']));
        $this->assertSame('https://portal.empresa.com.br/blog/3', url_manager::route('blog', ['page' => 3]));
    }

    public function test_head_uses_the_get_route(): void
    {
        $routes = static fn (router $router) => $router->get('/relatorios', fn () => 'relatório');

        $this->assertSame('relatório', $this->visit('HEAD', '/relatorios', $routes));
        $this->assertSame(404, $this->visit('HEAD', '/nada', $routes));
    }

    public function test_wrong_method_is_405_and_says_which_ones_are_accepted(): void
    {
        $routes = static function (router $router): void {
            $router->get('/pedidos', fn () => 'lista');
            $router->post('/pedidos', fn () => 'novo');
        };

        $this->assertSame(405, $this->visit('PUT', '/pedidos', $routes));
        $this->assertSame('GET, POST, HEAD, OPTIONS', headers::get('Allow'));
    }

    public function test_method_without_any_route_is_404_when_the_path_does_not_exist(): void
    {
        $this->assertSame(404, $this->visit('DELETE', '/nada', static fn (router $router) => $router->get('/pedidos', fn () => 'lista')));
    }

    public function test_options_is_answered_with_the_methods(): void
    {
        $this->assertNull($this->visit('OPTIONS', '/pedidos', static fn (router $router) => $router->get('/pedidos', fn () => 'lista')));
        $this->assertSame(204, headers::status_code());
        $this->assertSame('GET, HEAD, OPTIONS', headers::get('Allow'));
    }

    public function test_csrf_is_only_checked_when_a_route_exists(): void
    {
        $routes = static fn (router $router) => $router->post('/pedidos', fn () => 'novo');

        $this->assertSame(404, $this->visit('POST', '/nada', $routes));
        $this->assertSame(419, $this->visit('POST', '/pedidos', $routes));
    }

    public function test_method_field_that_is_a_list_is_ignored(): void
    {
        $_POST = ['_method' => ['PUT']];

        $this->assertSame('novo', $this->visit('POST', '/pedidos', static fn (router $router) => $router->post('/pedidos', fn () => 'novo')->without_csrf()));
    }

    public function test_route_that_ends_in_a_file_extension_reaches_the_handler(): void
    {
        $routes = static function (router $router): void {
            $router->get('/notas/{id}.pdf', fn ($id) => 'nota ' . $id);
            $router->get('/{slug}', fn ($slug) => 'página ' . $slug);
        };

        $this->assertSame('nota 42', $this->visit('GET', '/notas/42.pdf', $routes));
        $this->assertSame('página sobre', $this->visit('GET', '/sobre', $routes));

        // Imagem que não existe: 404 curto, sem a página do site.
        $this->assertNull($this->visit('GET', '/logo.png', $routes));
        $this->assertSame(404, headers::status_code());
        $this->assertNull($this->visit('GET', '/imagens/logo.png', $routes));
        $this->assertSame(404, headers::status_code());
    }

    public function test_group_with_empty_prefix(): void
    {
        $routes = static function (router $router): void {
            $router->group(['prefix' => '/'], function () use ($router): void {
                $router->get('/sobre', fn () => 'sobre');
                $router->group(['prefix' => 'admin'], fn () => $router->get('/', fn () => 'painel'));
            });
        };

        $this->assertSame('sobre', $this->visit('GET', '/sobre', $routes));
        $this->assertSame('painel', $this->visit('GET', '/admin', $routes));
    }

    #[DataProvider('handlers')]
    public function test_url_values_reach_the_right_parameters(callable $handler, string $expected): void
    {
        $this->assertSame($expected, $this->visit('GET', '/loja/7/camisa', static fn (router $router) => $router->get('/loja/{id}/{slug}', \Closure::fromCallable($handler))));
    }

    /** @return array<string, array{callable, string}> */
    public static function handlers(): array
    {
        return [
            'pela ordem, com outros nomes'         => [fn ($a, $b) => "{$a}-{$b}", '7-camisa'],
            'pelo nome, em outra ordem'            => [fn ($slug, $id) => "{$slug}-{$id}", 'camisa-7'],
            'o padrão não rouba o valor de outro'  => [fn (int $page = 1, $slug = '', $id = '') => "{$page}-{$slug}-{$id}", '1-camisa-7'],
            'sobrou parâmetro: usa o padrão'       => [fn ($id, $slug, string $tab = 'fotos') => "{$id}-{$slug}-{$tab}", '7-camisa-fotos'],
            'tipo com união'                       => [fn (int|string $id, string|null $slug) => gettype($id) . "-{$slug}", 'string-camisa'],
            'request no meio'                      => [fn (request $req, $slug) => $req->route('id') . '-' . $slug, '7-camisa'],
        ];
    }

    public function test_array_from_the_handler_is_json(): void
    {
        $out = $this->visit('GET', '/situacao', static fn (router $router) => $router->get('/situacao', fn () => ['ok' => true, 'itens' => []]));

        $this->assertSame('{"ok":true,"itens":[]}', $out);
        $this->assertStringContainsString('application/json', (string) headers::get('Content-Type'));
        $this->assertSame(200, headers::status_code());
    }

    public function test_model_list_and_page_from_the_handler_are_json(): void
    {
        $ana = new dispatch_customer(['name' => 'Ana', 'password' => 'segredo']);

        $results = [
            '{"name":"Ana"}'   => $ana,
            '[{"name":"Ana"}]' => new collection([$ana]),
        ];

        foreach ($results as $expected => $result) {
            $this->assertSame($expected, $this->visit('GET', '/clientes', static fn (router $router) => $router->get('/clientes', fn () => $result)));
            $this->assertStringContainsString('application/json', (string) headers::get('Content-Type'));
        }

        $page = new pagination([$ana], 1, 10, 1);
        $json = json_decode((string) $this->visit('GET', '/clientes', static fn (router $router) => $router->get('/clientes', fn () => $page)), true);
        $this->assertSame(json_decode(json_encode($page->to_array()), true), $json);
        $this->assertStringNotContainsString('segredo', json_encode($json));
    }

    /**
     * Texto que saiu, código do erro, ou null quando algo já respondeu sem texto.
     *
     * @param callable(router): mixed $routes
     */
    private function visit(string $method, string $uri, callable $routes): string|int|null
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI']    = $uri;
        $_SERVER['SCRIPT_NAME']    = '/index.php';

        headers::capture();
        request::forget_current();
        ob_clean();

        $router = new router('https://portal.empresa.com.br');
        eloquent_container::set('router', $router);
        $routes($router);

        try {
            $router->dispatch();
        } catch (response_finished) {
        }

        $out = (string) ob_get_contents();
        ob_clean();

        return $router->get_error() ?? ($out === '' ? null : $out);
    }
}

class dispatch_customer extends model
{
    protected string $table = 'customers';

    protected $fillable = ['name', 'password'];

    protected $hidden = ['password'];
}
