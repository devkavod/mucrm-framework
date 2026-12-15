<?php

namespace MUCRM\engine\eloquent;

/**
 * Finds the app's models: every file in a models folder under app/
 * (app/shared/models, app/modules/{module}/models, app/http/admin/models...).
 *
 * The namespace follows the folder, the same way the project autoload does:
 * app/modules/vendas/models/pedido.php → MUCRM\modules\vendas\models\pedido.
 *
 *   model_finder::using(prunable::class);              // models using the trait
 *   model_finder::implementing(personal_data::class);   // models implementing the contract
 */
final class model_finder
{
    /**
     * Every concrete model in the app.
     *
     * @return list<class-string<model>>
     */
    public static function all(?string $appPath = null): array
    {
        $app = rtrim(str_replace('\\', '/', $appPath ?? base_path('app')), '/');

        if (!is_dir($app)) {
            return [];
        }

        $classes  = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($app) + 1);
            $segments = explode('/', substr($relative, 0, -4));

            // Only files that live in a models folder (at any depth).
            if (!in_array('models', array_slice($segments, 0, -1), true)) {
                continue;
            }

            $class = 'MUCRM\\' . implode('\\', $segments);

            // Without the project autoload (tests, Studio): load the file, the same
            // way command_registry loads commands.
            if (!class_exists($class)) {
                require_once $file->getPathname();
            }

            if (!class_exists($class)) {
                continue;
            }

            $reflection = new \ReflectionClass($class);

            if ($reflection->isAbstract() || !$reflection->isSubclassOf(model::class)) {
                continue;
            }

            $classes[] = $class;
        }

        sort($classes);

        return $classes;
    }

    /**
     * Models that use the trait (directly, through a parent, or through another trait).
     *
     * @return list<class-string<model>>
     */
    public static function using(string $trait, ?string $appPath = null): array
    {
        return array_values(array_filter(
            self::all($appPath),
            static fn (string $class): bool => in_array($trait, self::traits_of($class), true)
        ));
    }

    /**
     * Models that implement the interface.
     *
     * @return list<class-string<model>>
     */
    public static function implementing(string $interface, ?string $appPath = null): array
    {
        return array_values(array_filter(
            self::all($appPath),
            static fn (string $class): bool => is_subclass_of($class, $interface)
        ));
    }

    /**
     * Traits of the class, of its parents, and of the traits those use.
     *
     * @return list<string>
     */
    public static function traits_of(string $class): array
    {
        $traits  = [];
        $classes = array_merge([$class], array_values(class_parents($class) ?: []));

        foreach ($classes as $current) {
            $pending = array_values(class_uses($current) ?: []);

            while ($pending !== []) {
                $trait = array_shift($pending);

                if (in_array($trait, $traits, true)) {
                    continue;
                }

                $traits[] = $trait;

                foreach (class_uses($trait) ?: [] as $inner) {
                    $pending[] = $inner;
                }
            }
        }

        return $traits;
    }
}
