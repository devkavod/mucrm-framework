<?php

namespace MUCRM\engine\console;

use MUCRM\engine\auth\permissions;
use MUCRM\engine\auth\roles;
use ReflectionFunction;
use ReflectionNamedType;

/**
 * permission:list — lista as permissões (app/permissions.php e app/modules/{modulo}/permissions.php).
 *
 *   php mucrm permission:list
 *   php mucrm permission:list --name=blog.*     só as permissões cujo nome casa com o padrão
 *
 * Mostra o nome completo (o que vai em can() e no middleware can:), o que a closure recebe
 * e o arquivo que a define. Quando o app/permissions.php substitui a regra de um módulo,
 * mostra também o arquivo substituído.
 *
 * Com papéis no banco (publish:roles + has_roles), entram também as permissões que só
 * existem nos papéis ("banco: supervisor-vendas, financeiro"); uma permissão com closure
 * que também está num papel avisa que a closure vence.
 */
final class permission_list_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $filter = null;

        foreach (array_slice($argv, 2) as $arg) {
            if (preg_match('/^--name=(.+)$/', $arg, $m)) {
                $filter = $m[1];
                continue;
            }

            $out->error("ERRO: opção desconhecida: {$arg}");
            $out->error('Uso: php mucrm permission:list [--name=blog.*]');

            return 1;
        }

        $rows      = [];
        $fromRoles = $this->role_permissions();

        foreach (permissions::definitions() as $name => $definition) {
            if ($filter !== null && !$this->matches($name, $filter)) {
                continue;
            }

            $file = $definition['file'];

            if ($definition['replaces'] !== null) {
                $file .= " (substitui {$definition['replaces']})";
            }

            if (isset($fromRoles[$name])) {
                $file .= ' (também no banco: ' . implode(', ', $fromRoles[$name]) . '; a closure vence)';
            }

            $rows[$name] = [$name, $this->receives($name, $definition['callback']), $file];
        }

        // Permissões que só existem nos papéis do banco.
        foreach ($fromRoles as $name => $roleNames) {
            if (isset($rows[$name]) || ($filter !== null && !$this->matches($name, $filter))) {
                continue;
            }

            $rows[$name] = [$name, $name === '*' || str_ends_with($name, '.*') ? 'grupo de permissões' : 'usuário', 'banco: ' . implode(', ', $roleNames)];
        }

        ksort($rows);
        $rows = array_values($rows);

        if ($rows === []) {
            $out->line('Nenhuma permissão encontrada.');

            return 0;
        }

        $headers = ['PERMISSÃO', 'RECEBE', 'ARQUIVO'];
        $widths  = array_map('mb_strlen', $headers);

        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i], mb_strlen($cell));
            }
        }

        $out->line($this->format($headers, $widths));

        foreach ($rows as $row) {
            $out->line($this->format($row, $widths));
        }

        $out->line();
        $out->line(count($rows) === 1 ? '1 permissão.' : count($rows) . ' permissões.');

        return 0;
    }

    /**
     * Permissão => papéis do banco que a têm; vazio sem papéis no banco.
     *
     * @return array<string, list<string>>
     */
    private function role_permissions(): array
    {
        if (!roles::in_use(null) || !roles::tables_exist()) {
            return [];
        }

        return roles::permission_roles();
    }

    /**
     * O que a closure recebe: "usuário", "visitante ou usuário", "usuário + product".
     * Os '*' rodam antes das outras permissões.
     */
    private function receives(string $name, \Closure $callback): string
    {
        if ($name === '*') {
            return 'antes de todas';
        }

        if (str_ends_with($name, '.*')) {
            return 'antes de ' . $name;
        }

        $parameters = (new ReflectionFunction($callback))->getParameters();
        $user       = $parameters[0] ?? null;
        // A mesma regra do permissions: visitante só com ?user, user $user = null ou fn () => ...
        $guest = $user === null
            || ($user->hasType() && $user->allowsNull())
            || ($user->isDefaultValueAvailable() && $user->getDefaultValue() === null);
        $text  = $guest ? 'visitante ou usuário' : 'usuário';

        foreach (array_slice($parameters, 1) as $parameter) {
            $type  = $parameter->getType();
            $text .= ' + ' . ($type instanceof ReflectionNamedType ? $this->short($type->getName()) : '$' . $parameter->getName());
        }

        return $text;
    }

    /** MUCRM\shared\models\product → product */
    private function short(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    private function matches(string $value, string $pattern): bool
    {
        return preg_match('/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/i', $value) === 1;
    }

    /**
     * @param list<string> $cells
     * @param list<int>    $widths
     */
    private function format(array $cells, array $widths): string
    {
        $line = '';

        foreach ($cells as $i => $cell) {
            $line .= $cell . str_repeat(' ', $widths[$i] - mb_strlen($cell) + 2);
        }

        return rtrim($line);
    }
}
