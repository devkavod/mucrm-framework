<?php

namespace MUCRM\engine\http\middleware;

/**
 * Keeps the short names (aliases) of the middleware used on routes: admin, user, auth:api...
 */
class middleware_registry
{
    /** @var array<string, class-string> */
    protected static array $aliases = [];

    /**
     * Middleware that ships with the framework. If the app uses the same alias, the app's one is used.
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
     * Finds the middleware classes in the folder (namespace MUCRM\http\middlewares) and registers them.
     * With no folder given: app/http/middlewares and app/modules/{module}/middlewares.
     *
     * @param string|null $directory Folder; default: app/http/middlewares and the modules'.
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
     * Registers each class's alias; classes that do not extend middleware, or have no alias,
     * are ignored.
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
     * Class for the given alias; if it is not a registered alias, returns the value itself.
     */
    public static function resolve(string $middleware): string
    {
        return self::$aliases[$middleware] ?? self::BUILT_IN[$middleware] ?? $middleware;
    }

    /**
     * Splits a route middleware into class and parameters.
     *
     *   'admin'            → [admin_auth::class, []]
     *   'auth:api'         → [authenticate_api::class, []]   (alias registered with ':')
     *   'can:product.edit' → [authorize::class, ['product.edit']]
     *   'role:admin,staff' → [class of the role alias, ['admin', 'staff']]
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function parse(string $middleware): array
    {
        // The whole name is an alias (e.g. 'auth:api'): no parameters.
        if (isset(self::$aliases[$middleware]) || isset(self::BUILT_IN[$middleware]) || !str_contains($middleware, ':')) {
            return [self::resolve($middleware), []];
        }

        [$alias, $parameters] = explode(':', $middleware, 2);

        return [self::resolve($alias), array_map('trim', explode(',', $parameters))];
    }

    /** @return array<string, class-string> Every alias and its class. */
    public static function all(): array
    {
        return self::$aliases;
    }
}
