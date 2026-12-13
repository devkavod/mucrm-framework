<?php

namespace MUCRM\engine\http\middleware;

/**
 * Registro de aliases de middleware (admin, user, auth:api, ...).
 */
class middleware_registry
{
    /** @var array<string, class-string> */
    protected static array $aliases = [];

    /**
     * Middlewares que já vêm no framework. Um alias igual no app vence.
     *
     * @var array<string, class-string>
     */
    private const BUILT_IN = [
        'can'              => authorize::class,
        'security.headers' => security_headers::class,
        'idempotency'      => idempotency::class,
        'cors'             => cors::class,
        'throttle'         => throttle::class,
        'signed'           => signed::class,
        'verified'         => verified::class,
        'webhook.signature' => verify_webhook::class,
    ];

    /**
     * Registra os middlewares encontrados na pasta (namespace MUCRM\http\middlewares).
     * Sem pasta informada: app/http/middlewares e app/modules/{modulo}/middlewares.
     *
     * @param string|null $directory Pasta; padrão: app/http/middlewares e as dos módulos.
     */
    public static function discover(?string $directory = null): void
    {
        if ($directory !== null) {
            self::register(self::classes_in($directory, 'MUCRM\\http\\middlewares\\'));

            return;
        }

        $app = rtrim(str_replace('\\', '/', \MUCRM\engine\core\kernel::base_path('app')), '/');

        $classes = self::classes_in($app . '/http/middlewares', 'MUCRM\\http\\middlewares\\');

        foreach (glob($app . '/modules/*/middlewares', GLOB_ONLYDIR) ?: [] as $dir) {
            $module  = basename(dirname($dir));
            $classes = array_merge($classes, self::classes_in($dir, "MUCRM\\modules\\{$module}\\middlewares\\"));
        }

        self::register($classes);
    }

    /** @return list<class-string> */
    private static function classes_in(string $directory, string $namespace): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $classes = [];

        foreach (scandir($directory) ?: [] as $file) {
            if (!str_ends_with(strtolower($file), '.php')) {
                continue;
            }

            $class = $namespace . pathinfo($file, PATHINFO_FILENAME);

            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * Registra o alias de cada classe; classes que não estendem middleware ou sem alias
     * são ignoradas.
     *
     * @param array<class-string> $classes
     */
    public static function register(array $classes): void
    {
        foreach ($classes as $class) {
            if (!class_exists($class) || !is_subclass_of($class, middleware::class)) {
                continue;
            }

            /** @var middleware $instance */
            $instance = new $class();
            $alias    = trim($instance->get_alias());

            if ($alias === '') {
                continue;
            }

            self::$aliases[$alias] = $class;
        }
    }

    /**
     * Classe do alias informado; se não for um alias registrado, devolve o próprio valor.
     */
    public static function resolve(string $middleware): string
    {
        return self::$aliases[$middleware] ?? self::BUILT_IN[$middleware] ?? $middleware;
    }

    /**
     * Separa o middleware da rota em classe e parâmetros.
     *
     *   'admin'            → [admin_auth::class, []]
     *   'auth:api'         → [authenticate_api::class, []]   (alias registrado com ':')
     *   'can:product.edit' → [authorize::class, ['product.edit']]
     *   'role:admin,staff' → [classe do alias role, ['admin', 'staff']]
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function parse(string $middleware): array
    {
        // O nome inteiro é um alias (ex.: 'auth:api'): sem parâmetros.
        if (isset(self::$aliases[$middleware]) || isset(self::BUILT_IN[$middleware]) || !str_contains($middleware, ':')) {
            return [self::resolve($middleware), []];
        }

        [$alias, $parameters] = explode(':', $middleware, 2);

        return [self::resolve($alias), array_map('trim', explode(',', $parameters))];
    }

    /** @return array<string, class-string> */
    public static function all(): array
    {
        return self::$aliases;
    }
}
