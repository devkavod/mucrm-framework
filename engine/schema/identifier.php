<?php

namespace MUCRM\engine\schema;

/**
 * Validation of table, column, and index names used in DDL.
 */
final class identifier
{
    /**
     * Validates a table, column, or index name (letters, numbers, and _, not starting
     * with a number).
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
