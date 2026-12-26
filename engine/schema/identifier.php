<?php

namespace MUCRM\engine\schema;

/**
 * Checks the names of tables, columns and indexes before they go into the SQL.
 */
final class identifier
{
    /**
     * Accepts only letters, numbers, and _, not starting with a number. This keeps
     * SQL commands from being hidden inside a name.
     *
     * @param string $name  Name to validate.
     * @param string $label Description used in the error message.
     * @return string The name with surrounding whitespace removed.
     * @throws builder_exception If the name is invalid.
     */
    public static function assert(string $name, string $label = 'identificador'): string
    {
        $name = trim($name);

        if ($name === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new builder_exception("{$label} inválido: [{$name}]");
        }

        return $name;
    }
}
