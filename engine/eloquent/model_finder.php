<?php

namespace MUCRM\engine\eloquent;

/**
 * Acha os models do app: todo arquivo numa pasta models dentro de app/
 * (app/shared/models, app/modules/{modulo}/models, app/http/admin/models...).
 *
 * O namespace segue a pasta, como no autoload do projeto:
 * app/modules/vendas/models/pedido.php → MUCRM\modules\vendas\models\pedido.
 *
 *   model_finder::using(prunable::class);              // models com a trait
 *   model_finder::implementing(personal_data::class);   // models com o contrato
 */
final class model_finder
{
    /**
     * Todos os models concretos do app.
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

            // Só o que está numa pasta models (em qualquer nível).
            if (!in_array('models', array_slice($segments, 0, -1), true)) {
                continue;
            }

            $class = 'MUCRM\\' . implode('\\', $segments);

            // Sem o autoload do projeto (testes, Studio): carrega o arquivo, como o
            // command_registry faz com os comandos.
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
     * Models que usam a trait (direto, por herança ou por outra trait).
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
     * Models que implementam a interface.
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
     * Traits da classe, das classes pai e das traits usadas por elas.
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
