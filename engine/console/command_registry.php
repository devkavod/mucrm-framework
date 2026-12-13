<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use ReflectionClass;

/**
 * Acha os comandos do app, como os middlewares e os jobs:
 *
 *   app/console/commands/*.php           namespace MUCRM\console\commands
 *   app/modules/{modulo}/commands/*.php  namespace MUCRM\modules\{modulo}\commands
 *
 * Cada classe estende console\command e declara $name. O nome vem da propriedade (sem
 * criar o objeto): listar os comandos não roda código do app.
 *
 * O que não dá para usar não derruba o CLI: vira um aviso no "php mucrm" (nome repetido,
 * nome que já é do framework, nome inválido, argumento obrigatório depois de opcional).
 */
final class command_registry
{
    /** Nome válido: clientes:importar, financeiro:fechar-mes, relatorio. */
    public const NAME_PATTERN = '/^[a-z][a-z0-9-]*(:[a-z0-9][a-z0-9-]*)*$/';

    /** @var array<string, array{commands: array<string, class-string<command>>, problems: list<string>}> */
    private static array $cache = [];

    /**
     * Comandos do app (nome => classe) e os avisos.
     *
     * @param list<string> $reserved Nomes do framework (não podem ser usados pelo app).
     * @return array{commands: array<string, class-string<command>>, problems: list<string>}
     */
    public static function discover(array $reserved = [], ?string $basePath = null): array
    {
        $basePath = rtrim(str_replace('\\', '/', $basePath ?? kernel::base_path()), '/');

        if (isset(self::$cache[$basePath])) {
            return self::$cache[$basePath];
        }

        $commands = [];
        $problems = [];

        foreach (self::files($basePath) as $file => $class) {
            $relative = ltrim(substr($file, strlen($basePath)), '/');

            if (!class_exists($class)) {
                // Sem o autoload do projeto (ou nome de arquivo diferente da classe): carrega o arquivo.
                require_once $file;
            }

            if (!class_exists($class)) {
                $problems[] = "{$relative}: a classe {$class} não foi encontrada no arquivo";

                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || !$reflection->isSubclassOf(command::class)) {
                continue;
            }

            $defaults = $reflection->getDefaultProperties();
            $name     = (string) ($defaults['name'] ?? '');

            if (!preg_match(self::NAME_PATTERN, $name)) {
                $problems[] = $name === ''
                    ? "{$relative}: falta \$name (ex.: clientes:importar)"
                    : "{$relative}: nome inválido [{$name}] (use letras minúsculas, números, '-' e ':')";

                continue;
            }

            if (in_array($name, $reserved, true)) {
                $problems[] = "{$relative}: [{$name}] já é um comando do framework (ignorado)";

                continue;
            }

            if (isset($commands[$name])) {
                $problems[] = "{$relative}: [{$name}] repetido (vale o de " . self::relative_of($commands[$name], $basePath) . ')';

                continue;
            }

            $argumentProblem = self::argument_problem((array) ($defaults['arguments'] ?? []));

            if ($argumentProblem !== null) {
                $problems[] = "{$relative}: {$argumentProblem}";

                continue;
            }

            $commands[$name] = $class;
        }

        ksort($commands);

        return self::$cache[$basePath] = ['commands' => $commands, 'problems' => $problems];
    }

    /** Testes: esquece o que foi descoberto. */
    public static function flush(): void
    {
        self::$cache = [];
    }

    /**
     * Arquivos de comando e a classe esperada em cada um, em ordem (o app antes dos módulos).
     *
     * @return array<string, string>
     */
    private static function files(string $basePath): array
    {
        $roots = [$basePath . '/app/console/commands' => 'MUCRM\\console\\commands\\'];

        $modules = glob($basePath . '/app/modules/*/commands', GLOB_ONLYDIR) ?: [];
        sort($modules);

        foreach ($modules as $dir) {
            $roots[str_replace('\\', '/', $dir)] = 'MUCRM\\modules\\' . basename(dirname($dir)) . '\\commands\\';
        }

        $files = [];

        foreach ($roots as $dir => $namespace) {
            $found = glob($dir . '/*.php') ?: [];
            sort($found);

            foreach ($found as $file) {
                $files[str_replace('\\', '/', $file)] = $namespace . basename($file, '.php');
            }
        }

        return $files;
    }

    /**
     * Argumento obrigatório depois de um opcional não tem como ser lido: avisa.
     *
     * @param array<string, string> $arguments
     */
    private static function argument_problem(array $arguments): ?string
    {
        $optionalSeen = null;

        foreach (array_keys($arguments) as $declared) {
            $declared = (string) $declared;

            if (str_ends_with($declared, '?')) {
                $optionalSeen = substr($declared, 0, -1);

                continue;
            }

            if ($optionalSeen !== null) {
                return "o argumento obrigatório <{$declared}> vem depois do opcional <{$optionalSeen}>";
            }
        }

        return null;
    }

    private static function relative_of(string $class, string $basePath): string
    {
        $file = str_replace('\\', '/', (string) (new ReflectionClass($class))->getFileName());

        return str_starts_with($file, $basePath . '/') ? substr($file, strlen($basePath) + 1) : $file;
    }
}
