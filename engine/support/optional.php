<?php

namespace MUCRM\engine\support;

use ArrayAccess;

/**
 * Proxy "null-safe" usado pelo helper optional().
 *
 * Acessar propriedades, chaves ou métodos de um valor null retorna null
 * em vez de gerar erro:
 *
 *   optional(auth())->name;          // null quando não há usuário logado
 *   optional($guild)->get_members(); // null quando $guild é null
 *   optional($row)['score'];         // null quando $row é null
 */
class optional implements ArrayAccess
{
    public function __construct(private mixed $value)
    {
    }

    public function __get(string $key): mixed
    {
        if (is_object($this->value)) {
            return $this->value->{$key} ?? null;
        }

        if (is_array($this->value)) {
            return $this->value[$key] ?? null;
        }

        return null;
    }

    public function __isset(string $key): bool
    {
        if (is_object($this->value)) {
            return isset($this->value->{$key});
        }

        if (is_array($this->value)) {
            return isset($this->value[$key]);
        }

        return false;
    }

    public function __call(string $method, array $arguments): mixed
    {
        if (is_object($this->value)) {
            return $this->value->{$method}(...$arguments);
        }

        return null;
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_array($this->value) || $this->value instanceof ArrayAccess
            ? isset($this->value[$offset])
            : false;
    }

    public function offsetGet(mixed $offset): mixed
    {
        return is_array($this->value) || $this->value instanceof ArrayAccess
            ? ($this->value[$offset] ?? null)
            : null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (is_array($this->value) || $this->value instanceof ArrayAccess) {
            $this->value[$offset] = $value;
        }
    }

    public function offsetUnset(mixed $offset): void
    {
        if (is_array($this->value) || $this->value instanceof ArrayAccess) {
            unset($this->value[$offset]);
        }
    }
}
