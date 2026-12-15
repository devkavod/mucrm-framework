<?php

namespace MUCRM\engine\console;

use MUCRM\engine\auth\permissions;
use MUCRM\engine\auth\roles;
use ReflectionFunction;
use ReflectionNamedType;

/**
 * permission:list — lists the permissions (app/permissions.php and app/modules/{module}/permissions.php).
 *
 *   php mucrm permission:list
 *   php mucrm permission:list --name=blog.*     only permissions whose name matches the pattern
 *
 * Shows the full name (what goes in can() and the can: middleware), what the closure receives
 * and the file that defines it. When app/permissions.php replaces a module rule,
 * it also shows the replaced file.
 *
 * With roles in the database (publish:roles + has_roles), permissions that only
 * exist on roles are included too ("database: sales-supervisor, billing"); a permission with a closure
 * that is also on a role notes that the closure wins.
 */
final class permission_list_command
{
    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        $filter = null;

        foreach (array_slice($argv, 2) as $arg) {
            if (preg_match('/^--name=(.+)$/', $arg, $m)) {
                $filter = $m[1];
                continue;
            }

            $out->error("ERROR: unknown option: {$arg}");
            $out->error('Usage: php mucrm permission:list [--name=blog.*]');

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
                $file .= " (replaces {$definition['replaces']})";
            }

            if (isset($fromRoles[$name])) {
                $file .= ' (also in the database: ' . implode(', ', $fromRoles[$name]) . '; the closure wins)';
            }

            $rows[$name] = [$name, $this->receives($name, $definition['callback']), $file];
        }

        // Permissions that only exist on database roles.
        foreach ($fromRoles as $name => $roleNames) {
            if (isset($rows[$name]) || ($filter !== null && !$this->matches($name, $filter))) {
                continue;
            }

            $rows[$name] = [$name, $name === '*' || str_ends_with($name, '.*') ? 'permission group' : 'user', 'database: ' . implode(', ', $roleNames)];
        }

        ksort($rows);
        $rows = array_values($rows);

        if ($rows === []) {
            $out->line('No permission found.');

            return 0;
        }

        $headers = ['PERMISSION', 'RECEIVES', 'FILE'];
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
        $out->line(count($rows) === 1 ? '1 permission.' : count($rows) . ' permissions.');

        return 0;
    }

    /**
     * Permission => database roles that have it; empty when there are no roles in the database.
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
     * What the closure receives: "user", "guest or user", "user + product".
     * The '*' ones run before the other permissions.
     */
    private function receives(string $name, \Closure $callback): string
    {
        if ($name === '*') {
            return 'before every one';
        }

        if (str_ends_with($name, '.*')) {
            return 'before ' . $name;
        }

        $parameters = (new ReflectionFunction($callback))->getParameters();
        $user       = $parameters[0] ?? null;
        // Same rule as permissions: a guest only with ?user, user $user = null or fn () => ...
        $guest = $user === null
            || ($user->hasType() && $user->allowsNull())
            || ($user->isDefaultValueAvailable() && $user->getDefaultValue() === null);
        $text  = $guest ? 'guest or user' : 'user';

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
