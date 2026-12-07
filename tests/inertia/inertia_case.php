<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\eloquent\container;
use MUCRM\engine\inertia\manager;
use MUCRM\engine\support\{url_manager, vite};
use PHPUnit\Framework\TestCase;

/**
 * Base dos testes do Inertia: isola $_SERVER, $_SESSION, o manager, o cache
 * do Vite e os arquivos gerados em public/ e themes/ da raiz temporária.
 */
abstract class inertia_case extends TestCase
{
    private array $server = [];

    private array $session = [];

    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->server  = $_SERVER;
        $this->session = $_SESSION ?? [];
        $_SESSION      = [];

        unset($_SERVER['HTTP_X_INERTIA'], $_SERVER['HTTP_X_INERTIA_VERSION']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI']    = '/';

        config::set('system.url', 'http://127.0.0.1/app');
        config::set('system.theme', 'default');
        url_manager::reset_cache();
        manager::flush();
        vite::flush();
        $this->reset_global_middleware();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $_SERVER  = $this->server;
        $_SESSION = $this->session;

        config::set('system.url', null);
        config::set('system.theme', null);
        config::set('system.stack', null);
        config::set('inertia', null);
        url_manager::reset_cache();
        manager::flush();
        vite::flush();
        container::set('router', null);
        $this->reset_global_middleware();
    }

    /** Cria um arquivo na raiz temporária do projeto, removido no tearDown. */
    protected function project_file(string $relative, string $contents): string
    {
        $path = base_path($relative);

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
        $this->created[] = $path;

        return $path;
    }

    /** @param array<string, string> $headers  'X-Inertia' => 'true' */
    protected function request(array $headers = [], string $method = 'GET', string $uri = '/'): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI']    = $uri;

        foreach ($headers as $name => $value) {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
    }

    private function reset_global_middleware(): void
    {
        (new \ReflectionProperty(kernel::class, 'middleware'))->setValue(null, []);
    }
}
