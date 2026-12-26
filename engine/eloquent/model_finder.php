<?php

namespace MUCRM\engine\eloquent;

/**
 * Finds the app's models: every file in a models folder under app/
 * (app/shared/models, app/modules/{module}/models, app/http/admin/models...).
 *
 * The namespace is made from the folder, as in the project's autoload:
 * app/modules/vendas/models/pedido.php → MUCRM\modules\vendas\models\pedido.
 *
 *   model_finder::using(prunable::class);              // models using the trait
 *   model_finder::implementing(personal_data::class);   // models with this interface
 */
final class model_finder
{
    /**
     * All the models of the app (abstract classes are left out).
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

            // Only files inside a models folder (at any level).
            if (!in_array('models', array_slice($segments, 0, -1), true)) {
                continue;
            }

            $class = 'MUCRM\\' . implode('\\', $segments);

            // When the project's autoload is not active (tests, for example), load the file, as
            // command_registry does with the commands.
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
     * Models that use the trait (in the class itself, in a parent class, or inside another trait).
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
     * Models that have this interface.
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
     * Traits of the class, of its parent classes, and the ones used inside those traits.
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
