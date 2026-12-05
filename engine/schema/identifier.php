<?php

namespace MUCRM\engine\schema;

final class identifier
{
    public static function assert(string $name, string $label = 'identificador'): string
    {
        $name = trim($name);

        if ($name === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new builder_exception("{$label} inválido: [{$name}]");
        }

        return $name;
    }
}
