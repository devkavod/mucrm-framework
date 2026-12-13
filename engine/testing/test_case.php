<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\core\kernel;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\http\headers;
use MUCRM\engine\http\response_finished;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\request;
use MUCRM\engine\support\session;
use MUCRM\engine\template\view;
use PHPUnit\Framework\TestCase;

/**
 * Teste de feature: chama as rotas do app sem servidor, passando pelo kernel inteiro
 * (rota, middleware, sessão, CSRF, validação e Inertia), dentro do processo do PHPUnit.
 *
 *   class customers_test extends test_case
 *   {
 *       use refresh_database;   // cada teste numa transação desfeita no fim
 *
 *       public function test_lista_os_clientes(): void
 *       {
 *           customer::factory()->count(10)->create();
 *
 *           $this->acting_as(user::factory()->create())
 *               ->get_json('/clientes')
 *               ->assert_ok()
 *               ->assert_json_count(10, 'data');
 *       }
 *   }
 *
 * A sessão continua de uma requisição para a outra dentro do mesmo teste, como num
 * navegador; o token CSRF vai sozinho nos POST/PUT/DELETE (without_csrf_token() tira).
 */
abstract class test_case extends TestCase
{
    /** Projeto já carregado neste processo (o kernel sobe uma vez). */
    private static ?string $bootedPath = null;

    /** @var array<string, mixed> $_SESSION entre uma requisição e outra. */
    private array $sessionData = [];

    /** @var array<string, string> Cookies recebidos, reenviados nas próximas requisições. */
    private array $cookieJar = [];

    /** @var array<string, string> Cabeçalhos de todas as requisições deste teste. */
    private array $defaultHeaders = [];

    /** Erro no app vira resposta 500 (como no site); false deixa o erro subir no teste. */
    private bool $handleExceptions = true;

    /** Manda o token CSRF da sessão nos POST/PUT/PATCH/DELETE. */
    private bool $sendCsrfToken = true;

    /** @var array<string, mixed> Superglobais de antes do teste. */
    private array $savedGlobals = [];

    /** Nível do buffer que captura a resposta (0 fora de uma requisição). */
    private int $outputLevel = 0;

    // ─── Ciclo do teste ──────────────────────────────────────────────────────

    protected function setUp(): void
    {
        parent::setUp();

        $this->savedGlobals = [
            'server' => $_SERVER,
            'get'    => $_GET,
            'post'   => $_POST,
            'cookie' => $_COOKIE,
            'files'  => $_FILES,
        ];

        self::boot_application($this->project_path());

        $_SESSION          = [];
        $this->sessionData = [];

        model::flush_model_cache();
        auth::flush_cache();

        $this->call_trait_hooks('set_up_');
    }

    protected function tearDown(): void
    {
        $this->call_trait_hooks('tear_down_');

        kernel::in_process(false);
        headers::release();
        request::forget_current();
        session::forget_request_state();
        model::flush_model_cache();
        auth::flush_cache();

        $_SERVER  = $this->savedGlobals['server'] ?? $_SERVER;
        $_GET     = $this->savedGlobals['get'] ?? [];
        $_POST    = $this->savedGlobals['post'] ?? [];
        $_COOKIE  = $this->savedGlobals['cookie'] ?? [];
        $_FILES   = $this->savedGlobals['files'] ?? [];
        $_SESSION = [];

        parent::tearDown();
    }

    /**
     * Raiz do projeto testado. O padrão é a do Composer (a pasta com o vendor/);
     * sobrescreva se os testes ficarem em outro lugar.
     */
    protected function project_path(): string
    {
        return kernel::base_path();
    }

    /**
     * Sobe o app uma vez por processo, pelo bootstrap/app.php do projeto (com o que ele
     * registrar: middlewares globais, por exemplo).
     */
    private static function boot_application(string $path): void
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');

        if (self::$bootedPath === $path) {
            return;
        }

        if (self::$bootedPath !== null) {
            throw new \LogicException('Um processo do PHPUnit testa um projeto só: já carregou [' . self::$bootedPath . '].');
        }

        \MUCRM\engine\support\env::reset();

        if (is_file($path . '/bootstrap/app.php')) {
            require $path . '/bootstrap/app.php';
        } else {
            kernel::boot($path);
        }

        self::$bootedPath = $path;
    }

    /** set_up_refresh_database(), tear_down_refresh_database()... dos traits usados. */
    private function call_trait_hooks(string $prefix): void
    {
        $traits = [];
        $class  = static::class;

        do {
            $traits = array_merge($traits, array_keys(class_uses($class) ?: []));
        } while ($class = get_parent_class($class));

        foreach (array_unique($traits) as $trait) {
            $method = $prefix . substr($trait, (int) strrpos($trait, '\\') + 1);

            if (method_exists($this, $method)) {
                $this->{$method}();
            }
        }
    }

    // ─── Antes da requisição ─────────────────────────────────────────────────

    /** Entra como o usuário (no guard informado) para as próximas requisições. */
    public function acting_as(object $user, string $guard = 'user'): static
    {
        $this->with_session_scope(static function () use ($user, $guard): void {
            auth::login($user, $guard);
        });

        return $this;
    }

    /** Token da API (Authorization: Bearer) nas próximas requisições. */
    public function with_token(string $token, string $type = 'Bearer'): static
    {
        return $this->with_header('Authorization', $type . ' ' . $token);
    }

    public function with_header(string $name, string $value): static
    {
        $this->defaultHeaders[$name] = $value;

        return $this;
    }

    /** @param array<string, string> $headers */
    public function with_headers(array $headers): static
    {
        foreach ($headers as $name => $value) {
            $this->with_header((string) $name, (string) $value);
        }

        return $this;
    }

    public function with_cookie(string $name, string $value): static
    {
        $this->cookieJar[$name] = $value;

        return $this;
    }

    /** @param array<string, mixed> $data Valores na sessão antes da próxima requisição. */
    public function with_session(array $data): static
    {
        $this->sessionData = array_merge($this->sessionData, $data);

        return $this;
    }

    /** Página de onde a requisição vem (o back() volta para ela). */
    public function from(string $url): static
    {
        return $this->with_header('Referer', $this->absolute_url($url));
    }

    /** Sem o token CSRF: para conferir que o formulário sem token recebe 419. */
    public function without_csrf_token(): static
    {
        $this->sendCsrfToken = false;

        return $this;
    }

    /** Erro no app sobe no teste, com o rastro, em vez de virar resposta 500. */
    public function without_exception_handling(): static
    {
        $this->handleExceptions = false;

        return $this;
    }

    /** @return array<string, mixed> A sessão como está agora. */
    public function session(): array
    {
        return $this->sessionData;
    }

    // ─── Requisições ─────────────────────────────────────────────────────────

    /** @param array<string, string> $headers */
    public function get(string $uri, array $headers = []): test_response
    {
        return $this->call('GET', $uri, [], $headers);
    }

    /** @param array<string, string> $headers */
    public function get_json(string $uri, array $headers = []): test_response
    {
        return $this->call('GET', $uri, [], ['Accept' => 'application/json'] + $headers);
    }

    /**
     * Visita Inertia (o clique num Link): a resposta é o JSON da página, com a versão
     * atual dos assets, como o cliente Inertia manda.
     *
     * @param array<string, string> $headers
     */
    public function get_inertia(string $uri, array $headers = []): test_response
    {
        return $this->call('GET', $uri, [], [
            'X-Inertia'         => 'true',
            'X-Inertia-Version' => \MUCRM\engine\inertia\manager::instance()->get_version(),
            'X-Requested-With'  => 'XMLHttpRequest',
            'Accept'            => 'text/html, application/xhtml+xml',
        ] + $headers);
    }

    /**
     * Formulário: POST com os campos em $_POST, como o navegador manda.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function post(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->call('POST', $uri, $data, $headers);
    }

    /**
     * Formulário com _method=PUT (o HTML só manda GET e POST).
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function put(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->call('POST', $uri, ['_method' => 'PUT'] + $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function patch(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->call('POST', $uri, ['_method' => 'PATCH'] + $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function delete(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->call('POST', $uri, ['_method' => 'DELETE'] + $data, $headers);
    }

    /**
     * API: o método de verdade e o corpo em JSON.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function post_json(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->json('POST', $uri, $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function put_json(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->json('PUT', $uri, $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function patch_json(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->json('PATCH', $uri, $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function delete_json(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->json('DELETE', $uri, $data, $headers);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function json(string $method, string $uri, array $data = [], array $headers = []): test_response
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->call($method, $uri, [], ['Content-Type' => 'application/json', 'Accept' => 'application/json'] + $headers, $body);
    }

    /**
     * Requisição completa: monta as superglobais, roda o kernel e devolve a resposta.
     *
     * @param array<string, mixed>  $data    Campos do formulário (GET: vão para a query string).
     * @param array<string, string> $headers
     * @param string|null           $body    Corpo cru (JSON).
     */
    public function call(string $method, string $uri, array $data = [], array $headers = [], ?string $body = null): test_response
    {
        $method = strtoupper($method);

        $this->prepare_globals($method, $uri, $data, array_merge($this->defaultHeaders, $headers));

        request::forget_current($body);
        session::forget_request_state();
        model::flush_model_cache();
        auth::flush_cache();

        headers::capture();
        ob_start();
        $this->outputLevel = ob_get_level();
        kernel::in_process(true, $this->outputLevel);

        $_SESSION = $this->sessionData;
        session::start();

        $exception = null;

        try {
            kernel::handle_request();
        } catch (response_finished) {
            // Fim normal: redirect, json(), abort() ou o fim do kernel.
        } catch (\Throwable $e) {
            if (!$this->handleExceptions) {
                $this->finish_request();

                throw $e;
            }

            // Como o manipulador de erro do site: descarta o que saiu e mostra o 500.
            $exception = $e;
            kernel::flush_output_buffers();
            \MUCRM\engine\http\status::send(500);
            echo view::render_error(500, [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
                'trace'   => $e->getTraceAsString(),
            ]);
        }

        // Sem Content-Type, o PHP manda o padrão dele (text/html; charset=UTF-8).
        if (headers::get('Content-Type') === null && ob_get_length() > 0) {
            headers::set('Content-Type: ' . (ini_get('default_mimetype') ?: 'text/html') . '; charset=' . (ini_get('default_charset') ?: 'UTF-8'));
        }

        // header_register_callback do site: os cabeçalhos de segurança entram por último.
        \MUCRM\engine\http\security_headers::send();

        // Buffers que o app deixou abertos entram na resposta, como no site.
        while (ob_get_level() > $this->outputLevel) {
            ob_end_flush();
        }

        $output = ob_get_level() === $this->outputLevel ? (string) ob_get_clean() : '';

        \MUCRM\engine\http\idempotency::finish($output);

        $response = new test_response(
            headers::status_code(),
            $output,
            headers::all(),
            headers::cookies(),
            is_array($_SESSION ?? null) ? $_SESSION : [],
            $exception,
        );

        foreach ($response->cookies as $name => $cookie) {
            $this->cookieJar[$name] = $cookie['value'];
        }

        $this->sessionData = $response->session;
        $this->finish_request();

        return $response;
    }

    // ─── Banco ───────────────────────────────────────────────────────────────

    /**
     * A tabela tem uma linha com estes valores.
     *
     * @param array<string, mixed> $values
     */
    protected function assert_database_has(string $table, array $values, ?string $connection = null): void
    {
        $this->assertGreaterThan(
            0,
            $this->database_query($table, $values, $connection)->count(),
            "A tabela [{$table}] não tem uma linha com " . json_encode($values, JSON_UNESCAPED_UNICODE) . '.'
        );
    }

    /** @param array<string, mixed> $values */
    protected function assert_database_missing(string $table, array $values, ?string $connection = null): void
    {
        $this->assertSame(
            0,
            $this->database_query($table, $values, $connection)->count(),
            "A tabela [{$table}] não deveria ter uma linha com " . json_encode($values, JSON_UNESCAPED_UNICODE) . '.'
        );
    }

    protected function assert_database_count(string $table, int $count, ?string $connection = null): void
    {
        $this->assertSame($count, $this->database_query($table, [], $connection)->count(), "A tabela [{$table}] não tem {$count} linha(s).");
    }

    /** @param array<string, mixed> $values */
    private function database_query(string $table, array $values, ?string $connection): builder
    {
        $db = $connection === null
            ? container::get('db')
            : \MUCRM\engine\database\connection::get_instance($connection);

        $query = new builder($db, $table);

        foreach ($values as $column => $value) {
            $value === null ? $query->where_null($column) : $query->where($column, $value);
        }

        return $query;
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    /**
     * $_SERVER, $_GET, $_POST e $_COOKIE de uma requisição, com o endereço do
     * system.url (a pasta do site entra na frente do caminho).
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    private function prepare_globals(string $method, string $uri, array $data, array $headers): void
    {
        $base   = parse_url($this->base_url());
        $scheme = (string) ($base['scheme'] ?? 'http');
        $host   = (string) ($base['host'] ?? '127.0.0.1');
        $port   = (int) ($base['port'] ?? ($scheme === 'https' ? 443 : 80));
        $folder = rtrim((string) ($base['path'] ?? ''), '/');

        // URL completa no teste: fica só o caminho e a query.
        if (preg_match('#^https?://#i', $uri)) {
            $parts = parse_url($uri);
            $uri   = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        } else {
            $uri = $folder . '/' . ltrim($uri, '/');
        }

        [$path, $query] = array_pad(explode('?', $uri, 2), 2, '');

        $get = [];
        parse_str($query, $get);

        if ($method === 'GET' && $data !== []) {
            $get   = array_merge($get, $data);
            $query = http_build_query($get);
            $data  = [];
        }

        $server = [];

        // Mantém o que é do processo (argv, PATH...) e tira os cabeçalhos da requisição anterior.
        foreach ($this->savedGlobals['server'] ?? $_SERVER as $key => $value) {
            if (!str_starts_with((string) $key, 'HTTP_') && !in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'HTTPS'], true)) {
                $server[$key] = $value;
            }
        }

        $server = array_merge($server, [
            'REQUEST_METHOD'  => $method,
            'REQUEST_URI'     => $path . ($query !== '' ? '?' . $query : ''),
            'QUERY_STRING'    => $query,
            'SCRIPT_NAME'     => $folder . '/index.php',
            'PHP_SELF'        => $folder . '/index.php',
            'SCRIPT_FILENAME' => kernel::base_path('public/index.php'),
            'SERVER_NAME'     => $host,
            'SERVER_PORT'     => (string) $port,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REMOTE_ADDR'     => '127.0.0.1',
            'REQUEST_TIME'    => time(),
            'REQUEST_TIME_FLOAT' => microtime(true),
            'HTTP_HOST'       => $host . (in_array($port, [80, 443], true) ? '' : ':' . $port),
            'HTTP_ACCEPT'     => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'HTTP_USER_AGENT' => 'MUCRM test_case',
        ]);

        if ($scheme === 'https') {
            $server['HTTPS'] = 'on';
        }

        // O token CSRF da sessão, como o formulário (ou o axios) mandaria.
        if ($this->sendCsrfToken && $method !== 'GET' && $method !== 'HEAD') {
            $this->sessionData['_token'] ??= bin2hex(random_bytes(32));
            $headers += ['X-CSRF-TOKEN' => (string) $this->sessionData['_token']];
        }

        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', (string) $name));

            if ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $server[$key] = (string) $value;
            } else {
                $server['HTTP_' . $key] = (string) $value;
            }
        }

        if ($this->cookieJar !== []) {
            $server['HTTP_COOKIE'] = http_build_query($this->cookieJar, '', '; ');
        }

        $_SERVER = $server;
        $_GET    = $get;
        $_POST   = $method === 'GET' ? [] : $data;
        $_COOKIE = $this->cookieJar;
        $_FILES  = [];
    }

    /** Fecha o modo de requisição do kernel (o PHPUnit volta a ser o dono da saída). */
    private function finish_request(): void
    {
        while ($this->outputLevel > 0 && ob_get_level() >= $this->outputLevel) {
            ob_end_clean();
        }

        $this->outputLevel = 0;
        kernel::in_process(false);
        headers::release();
    }

    /** Roda o código com $_SESSION apontando para a sessão do teste. */
    private function with_session_scope(callable $callback): void
    {
        $_SESSION = $this->sessionData;

        try {
            $callback();
        } finally {
            $this->sessionData = is_array($_SESSION ?? null) ? $_SESSION : [];
            auth::flush_cache();
        }
    }

    private function base_url(): string
    {
        $url = trim((string) config('system.url', ''));

        return $url !== '' ? $url : 'http://127.0.0.1';
    }

    private function absolute_url(string $url): string
    {
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        return rtrim($this->base_url(), '/') . '/' . ltrim($url, '/');
    }
}
