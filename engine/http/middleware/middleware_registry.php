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
     * Registra os middlewares encontrados na pasta (namespace MUCRM\http\middlewares).
     *
     * @param string|null $directory Pasta; padrão: app/http/middlewares.
     */
    public static function discover(?string $directory = null): void
    {
        $directory = $directory ?? (defined('MUCRM_APP_PATH')
            ? MUCRM_APP_PATH . DIRECTORY_SEPARATOR . 'http' . DIRECTORY_SEPARATOR . 'middlewares'
            : \MUCRM\engine\core\kernel::base_path('app/http/middlewares'));

        if (!is_dir($directory)) {
            return;
        }

        $classes = [];

        foreach (scandir($directory) ?: [] as $file) {
            if (!str_ends_with(strtolower($file), '.php')) {
                continue;
            }

            $base  = pathinfo($file, PATHINFO_FILENAME);
            $class = 'MUCRM\\http\\middlewares\\' . $base;

            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        self::register($classes);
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
        if (isset(self::$aliases[$middleware])) {
            return self::$aliases[$middleware];
        }

        return $middleware;
    }

    /** @return array<string, class-string> */
    public static function all(): array
    {
        return self::$aliases;
    }
}
