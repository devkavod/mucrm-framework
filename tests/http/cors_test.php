<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\core\config;
use MUCRM\engine\http\cors;
use MUCRM\engine\http\middleware\middleware_registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CORS: preflight, origens permitidas e bloqueadas, credenciais e caminhos.
 * resolve() decide sem enviar nada; o envio real está em throttle_cors_server_test.
 */
class cors_test extends TestCase
{
    private mixed $previous;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous = config('cors');
    }

    protected function tearDown(): void
    {
        config::set('cors', $this->previous);

        parent::tearDown();
    }

    private function configure(array $cors): void
    {
        config::set('cors', $cors + [
            'paths'           => ['api/*'],
            'allowed_origins' => ['https://app.empresa.com.br'],
        ]);
    }

    private function request(string $method, string $path, ?string $origin, array $extra = []): array
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI'    => $path,
            'SCRIPT_NAME'    => '/index.php',
        ];

        if ($origin !== null) {
            $server['HTTP_ORIGIN'] = $origin;
        }

        return $server + $extra;
    }

    private function preflight(string $origin, string $path = '/api/pedidos', array $extra = []): array
    {
        return $this->request('OPTIONS', $path, $origin, $extra + [
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD'  => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type, authorization',
        ]);
    }

    // ─── Sem configuração ────────────────────────────────────────────────────

    public function test_without_config_nothing_changes(): void
    {
        config::set('cors', null);

        $this->assertSame([], cors::settings()['paths']);
        $this->assertNull(cors::resolve($this->preflight('https://app.empresa.com.br')));
    }

    public function test_request_without_origin_is_not_cors(): void
    {
        $this->configure([]);

        $this->assertNull(cors::resolve($this->request('GET', '/api/pedidos', null)));
    }

    public function test_path_outside_paths_is_ignored(): void
    {
        $this->configure([]);

        $this->assertNull(cors::resolve($this->preflight('https://app.empresa.com.br', '/admin/pedidos')));
    }

    // ─── Preflight ───────────────────────────────────────────────────────────

    public function test_preflight_from_allowed_origin(): void
    {
        $this->configure(['max_age' => 3600]);

        $result = cors::resolve($this->preflight('https://app.empresa.com.br'));

        $this->assertTrue($result['preflight']);
        $this->assertSame(204, $result['status']);
        $this->assertSame([
            'Vary'                         => 'Origin, Access-Control-Request-Method, Access-Control-Request-Headers',
            'Access-Control-Allow-Origin'  => 'https://app.empresa.com.br',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Requested-With, X-Request-ID, Idempotency-Key',
            'Access-Control-Max-Age'       => '3600',
        ], $result['headers']);
    }

    public function test_preflight_from_other_origin_has_no_allow_origin(): void
    {
        $this->configure([]);

        $result = cors::resolve($this->preflight('https://site-de-fora.com'));

        // Responde 204 sem chegar no handler, mas o navegador bloqueia: falta Allow-Origin.
        $this->assertTrue($result['preflight']);
        $this->assertSame(204, $result['status']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $result['headers']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Methods', $result['headers']);
    }

    public function test_options_without_request_method_is_not_preflight(): void
    {
        $this->configure([]);

        $result = cors::resolve($this->request('OPTIONS', '/api/pedidos', 'https://app.empresa.com.br'));

        $this->assertFalse($result['preflight']);
        $this->assertNull($result['status']);
    }

    public function test_wildcard_methods_and_headers_echo_what_was_asked(): void
    {
        $this->configure(['allowed_methods' => ['*'], 'allowed_headers' => ['*']]);

        $headers = cors::resolve($this->preflight('https://app.empresa.com.br'))['headers'];

        $this->assertSame('POST', $headers['Access-Control-Allow-Methods']);
        $this->assertSame('content-type, authorization', $headers['Access-Control-Allow-Headers']);
    }

    public function test_max_age_zero_is_omitted(): void
    {
        $this->configure(['max_age' => 0]);

        $this->assertArrayNotHasKey('Access-Control-Max-Age', cors::resolve($this->preflight('https://app.empresa.com.br'))['headers']);
    }

    // ─── Requisição normal ───────────────────────────────────────────────────

    public function test_actual_request_gets_allow_origin_and_exposed_headers(): void
    {
        $this->configure(['exposed_headers' => ['X-Request-ID', 'Retry-After']]);

        $result = cors::resolve($this->request('POST', '/api/pedidos', 'https://app.empresa.com.br'));

        $this->assertFalse($result['preflight']);
        $this->assertNull($result['status']);
        $this->assertSame([
            'Vary'                          => 'Origin',
            'Access-Control-Allow-Origin'   => 'https://app.empresa.com.br',
            'Access-Control-Expose-Headers' => 'X-Request-ID, Retry-After',
        ], $result['headers']);
    }

    public function test_actual_request_from_other_origin(): void
    {
        $this->configure([]);

        $result = cors::resolve($this->request('GET', '/api/pedidos', 'https://site-de-fora.com'));

        $this->assertSame(['Vary' => 'Origin'], $result['headers']);
    }

    // ─── Credenciais ─────────────────────────────────────────────────────────

    public function test_any_origin_without_credentials_uses_star(): void
    {
        $this->configure(['allowed_origins' => ['*']]);

        $headers = cors::resolve($this->request('GET', '/api/catalogo', 'https://qualquer.com'))['headers'];

        $this->assertSame('*', $headers['Access-Control-Allow-Origin']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $headers);
    }

    public function test_credentials_never_use_star(): void
    {
        $this->configure(['allowed_origins' => ['*'], 'supports_credentials' => true]);

        foreach ([$this->request('GET', '/api/conta', 'https://qualquer.com'), $this->preflight('https://qualquer.com')] as $server) {
            $headers = cors::resolve($server)['headers'];

            $this->assertSame('https://qualquer.com', $headers['Access-Control-Allow-Origin']);
            $this->assertSame('true', $headers['Access-Control-Allow-Credentials']);
        }
    }

    // ─── Origens e caminhos ──────────────────────────────────────────────────

    /** @return array<string, array{string, list<string>, bool}> */
    public static function origins(): array
    {
        return [
            'igual'                       => ['https://app.empresa.com.br', ['https://app.empresa.com.br'], true],
            'maiúsculas'                  => ['https://APP.empresa.com.br', ['https://app.empresa.com.br'], true],
            'barra final na lista'        => ['https://app.empresa.com.br', ['https://app.empresa.com.br/'], true],
            'outra porta'                 => ['https://app.empresa.com.br:8443', ['https://app.empresa.com.br'], false],
            'outro esquema'               => ['http://app.empresa.com.br', ['https://app.empresa.com.br'], false],
            'curinga de subdomínio'       => ['https://parceiros.empresa.com.br', ['https://*.empresa.com.br'], true],
            'curinga com dois níveis'     => ['https://a.b.empresa.com.br', ['https://*.empresa.com.br'], true],
            'curinga não pega o domínio'  => ['https://empresa.com.br', ['https://*.empresa.com.br'], false],
            'sufixo falso'                => ['https://empresa.com.br.evil.io', ['https://*.empresa.com.br'], false],
            'prefixo falso'               => ['https://evilempresa.com.br', ['https://*.empresa.com.br'], false],
            'localhost com porta'         => ['http://localhost:5173', ['http://localhost:5173'], true],
            'null só se listado'          => ['null', ['https://app.empresa.com.br'], false],
            'qualquer'                    => ['https://x.io', ['*'], true],
            'lista vazia'                 => ['https://app.empresa.com.br', [], false],
        ];
    }

    #[DataProvider('origins')]
    public function test_origin_allowed(string $origin, array $allowed, bool $expected): void
    {
        $this->assertSame($expected, cors::origin_allowed($origin, $allowed));
    }

    /** @return array<string, array{string, list<string>, bool}> */
    public static function paths(): array
    {
        return [
            'api/* pega a raiz'      => ['/api', ['api/*'], true],
            'api/* pega abaixo'      => ['/api/v1/pedidos', ['api/*'], true],
            'api/* não pega apix'    => ['/apix', ['api/*'], false],
            'exato'                  => ['/catalogo.json', ['catalogo.json'], true],
            'exato não pega abaixo'  => ['/catalogo.json/x', ['catalogo.json'], false],
            'qualquer'               => ['/admin', ['*'], true],
            'barra no padrão'        => ['/api/x', ['/api/*'], true],
            'vazio'                  => ['/api/x', [], false],
        ];
    }

    #[DataProvider('paths')]
    public function test_path_matches(string $path, array $patterns, bool $expected): void
    {
        $this->assertSame($expected, cors::path_matches($path, $patterns));
    }

    public function test_project_in_a_subfolder(): void
    {
        $this->configure([]);

        $server = $this->preflight('https://app.empresa.com.br', '/loja/public/api/pedidos');
        $server['SCRIPT_NAME'] = '/loja/public/index.php';

        $this->assertSame(204, cors::resolve($server)['status']);
    }

    public function test_settings_accept_comma_strings(): void
    {
        config::set('cors', [
            'paths'           => 'api/*, webhooks/*',
            'allowed_origins' => 'https://a.com, https://b.com,',
            'allowed_methods' => ['get', 'post'],
        ]);

        $settings = cors::settings();

        $this->assertSame(['api/*', 'webhooks/*'], $settings['paths']);
        $this->assertSame(['https://a.com', 'https://b.com'], $settings['allowed_origins']);
        $this->assertSame(['GET', 'POST'], $settings['allowed_methods']);
    }

    // ─── Middleware e kernel ─────────────────────────────────────────────────

    public function test_middleware_ignores_paths(): void
    {
        $this->configure(['paths' => []]);

        $server = $this->request('GET', '/catalogo.json', 'https://app.empresa.com.br');

        $this->assertNull(cors::resolve($server));
        $this->assertSame('https://app.empresa.com.br', cors::resolve($server, null, true)['headers']['Access-Control-Allow-Origin']);
    }

    public function test_middleware_aliases_are_built_in(): void
    {
        $this->assertSame(\MUCRM\engine\http\middleware\cors::class, middleware_registry::resolve('cors'));
        $this->assertSame([\MUCRM\engine\http\middleware\throttle::class, ['60', '1']], middleware_registry::parse('throttle:60,1'));
        $this->assertSame([\MUCRM\engine\http\middleware\throttle::class, ['api']], middleware_registry::parse('throttle:api'));
    }

    public function test_kernel_answers_preflight_before_router_and_maintenance(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/engine/core/kernel.php');

        $cors        = strpos($source, 'cors::intercept()');
        $maintenance = strpos($source, 'maintenance::intercept()');
        $router      = strpos($source, '$router->dispatch()');

        $this->assertNotFalse($cors);
        $this->assertLessThan($maintenance, $cors);
        $this->assertLessThan($router, $cors);
    }
}
