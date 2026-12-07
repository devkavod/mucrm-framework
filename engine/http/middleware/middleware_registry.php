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
