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
use PHPUnit\Framework\TestCase;

/**
 * Tests the app's routes without a web server. The request goes through everything a real one
 * does (route, middleware, session, CSRF, validation and Inertia), inside PHPUnit.
 *
 *   class customers_test extends test_case
 *   {
 *       use refresh_database;   // what each test writes in the database is undone at the end
 *
 *       public function test_lista_os_clientes(): void
 *       {
 *           customer::factory()->count(10)->create();
 *
 *           $this->acting_as(user::factory()->create())
 *               ->get_json('/customers')
 *               ->assert_ok()
 *               ->assert_json_count(10, 'data');
 *       }
 *   }
 *
 * The session stays between the requests of the same test, like in a browser, and the CSRF token
 * goes with POST, PUT and DELETE (without_csrf_token() leaves it out).
 */
abstract class test_case extends TestCase
{
    /** Project already loaded in this process (the kernel boots once). */
    private static ?string $bootedPath = null;

    /** @var array<string, mixed> $_SESSION between one request and the next. */
    private array $sessionData = [];

    /** @var array<string, string> Cookies received, sent again on the next requests. */
    private array $cookieJar = [];

    /** @var array<string, string> Headers on every request in this test. */
    private array $defaultHeaders = [];

    /** true: an app error becomes a 500, as on the site. false: the error stops the test. */
    private bool $handleExceptions = true;

    /** Sends the session CSRF token on POST/PUT/PATCH/DELETE. */
    private bool $sendCsrfToken = true;

    /** @var array<string, mixed> Superglobals from before the test. */
    private array $savedGlobals = [];

    /** Which output buffer holds the response (0 outside a request). */
    private int $outputLevel = 0;

    // Test lifecycle

    /** Prepares the app before each test. */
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

    /** Puts everything back as it was after each test. */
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
     * Root of the project under test. The default is Composer's (the folder with vendor/);
     * override this if the tests live somewhere else.
     */
    protected function project_path(): string
    {
        return kernel::base_path();
    }

    /**
     * Starts the app only once, with the project's bootstrap/app.php (so the global middleware
     * registered there also works in the tests).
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

    /** Calls the methods of the traits in use, such as set_up_refresh_database(). */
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

    // Before the request

    /** Signs in as this user (on the given guard) for the next requests. */
    public function acting_as(object $user, string $guard = 'user'): static
    {
        $this->with_session_scope(static function () use ($user, $guard): void {
            auth::login($user, $guard);
        });

        return $this;
    }

    /** API token (Authorization: Bearer) on the next requests. */
    public function with_token(string $token, string $type = 'Bearer'): static
    {
        return $this->with_header('Authorization', $type . ' ' . $token);
    }

    /** Sends this header in the next requests. */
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

    /** Sends this cookie in the next requests. */
    public function with_cookie(string $name, string $value): static
    {
        $this->cookieJar[$name] = $value;

        return $this;
    }

    /** @param array<string, mixed> $data Values in the session before the next request. */
    public function with_session(array $data): static
    {
        $this->sessionData = array_merge($this->sessionData, $data);

        return $this;
    }

    /** Page the request comes from (back() returns there). */
    public function from(string $url): static
    {
        return $this->with_header('Referer', $this->absolute_url($url));
    }

    /** No CSRF token: to check that a form without one gets 419. */
    public function without_csrf_token(): static
    {
        $this->sendCsrfToken = false;

        return $this;
    }

    /** An app error stops the test and shows where it happened, instead of becoming a 500. */
    public function without_exception_handling(): static
    {
        $this->handleExceptions = false;

        return $this;
    }

    /** @return array<string, mixed> The session as it is now. */
    public function session(): array
    {
        return $this->sessionData;
    }

    // Requests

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
     * A visit made by Inertia (a click on a Link): the answer is the JSON of the page. It accepts
     * any version of the build files, so the page never answers "reload".
     *
     * @param array<string, string> $headers
     */
    public function get_inertia(string $uri, array $headers = []): test_response
    {
        return $this->call('GET', $uri, [], [
            'X-Inertia'         => 'true',
            'X-Inertia-Version' => '*',
            'X-Requested-With'  => 'XMLHttpRequest',
            'Accept'            => 'text/html, application/xhtml+xml',
        ] + $headers);
    }

    /**
     * Form: POST with the fields in $_POST, the way a browser sends them.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function post(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->call('POST', $uri, $data, $headers);
    }

    /**
     * Form with _method=PUT (HTML only sends GET and POST).
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function put(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->call('POST', $uri, ['_method' => 'PUT'] + $data, $headers);
    }

    /**
     * Form with _method=PATCH.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function patch(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->call('POST', $uri, ['_method' => 'PATCH'] + $data, $headers);
    }

    /**
     * Form with _method=DELETE.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function delete(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->call('POST', $uri, ['_method' => 'DELETE'] + $data, $headers);
    }

    /**
     * API: the real method and a JSON body.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function post_json(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->json('POST', $uri, $data, $headers);
    }

    /**
     * API: PUT with a JSON body.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function put_json(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->json('PUT', $uri, $data, $headers);
    }

    /**
     * API: PATCH with a JSON body.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function patch_json(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->json('PATCH', $uri, $data, $headers);
    }

    /**
     * API: DELETE with a JSON body.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function delete_json(string $uri, array $data = [], array $headers = []): test_response
    {
        return $this->json('DELETE', $uri, $data, $headers);
    }

    /**
     * API: any method, with a JSON body.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public function json(string $method, string $uri, array $data = [], array $headers = []): test_response
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->call($method, $uri, [], ['Content-Type' => 'application/json', 'Accept' => 'application/json'] + $headers, $body);
    }

    /**
     * Makes the request: fills $_SERVER, $_GET, $_POST and $_COOKIE, runs the kernel and returns the
     * response. The other methods use this one.
     *
     * @param array<string, mixed>  $data    Form fields (GET: they go on the query string).
     * @param array<string, string> $headers
     * @param string|null           $body    Raw body (JSON).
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
            // A normal end: redirect, json(), abort() or the kernel finishing.
        } catch (\Throwable $e) {
            if (!$this->handleExceptions) {
                $this->finish_request();

                throw $e;
            }

            // Same as on the site: discard what was printed and show the error page.
            $exception = $e;
            kernel::flush_output_buffers();
            \MUCRM\engine\http\error_response::send_exception($e);
        }

        // With no Content-Type, PHP sends its default (text/html; charset=UTF-8).
        if (headers::get('Content-Type') === null && ob_get_length() > 0) {
            headers::set('Content-Type: ' . (ini_get('default_mimetype') ?: 'text/html') . '; charset=' . (ini_get('default_charset') ?: 'UTF-8'));
        }

        // The security headers go last, as on the site.
        \MUCRM\engine\http\security_headers::send();

        // Output buffers the app left open are part of the response, as on the site.
        while (ob_get_level() > $this->outputLevel) {
            ob_end_flush();
        }

        $output = ob_get_level() === $this->outputLevel ? (string) ob_get_clean() : '';

        \MUCRM\engine\http\idempotency::finish($output);

        // The web server never sends a body on HEAD.
        if ($method === 'HEAD') {
            $output = '';
        }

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

    // Database

    /**
     * Fails if the table has no row with these values.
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

    /** @param array<string, mixed> $values Fails if the table has a row with these values. */
    protected function assert_database_missing(string $table, array $values, ?string $connection = null): void
    {
        $this->assertSame(
            0,
            $this->database_query($table, $values, $connection)->count(),
            "A tabela [{$table}] não deveria ter uma linha com " . json_encode($values, JSON_UNESCAPED_UNICODE) . '.'
        );
    }

    /** Fails if the table does not have exactly this many rows. */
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

    // Helpers

    /**
     * Fills $_SERVER, $_GET, $_POST and $_COOKIE for a request. The address comes from system.url
     * (when the site is in a folder, it is added before the path).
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

        // A full URL in the test: keep only the path and the query.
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

        // Keep what is not from the web (argv, PATH...) and drop the headers of the previous request.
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

        // Send the CSRF token of the session, as a form (or axios) does.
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

    /** Ends the kernel's test mode and gives the output back to PHPUnit. */
    private function finish_request(): void
    {
        while ($this->outputLevel > 0 && ob_get_level() >= $this->outputLevel) {
            ob_end_clean();
        }

        $this->outputLevel = 0;
        kernel::in_process(false);
        headers::release();
    }

    /** Runs the function with $_SESSION holding the session of this test. */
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
