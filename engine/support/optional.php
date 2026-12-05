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
    /** @param mixed $value Valor envolvido (pode ser null). */
    public function __construct(private mixed $value)
    {
    }

    /** Propriedade do objeto ou chave do array; null se não existir. */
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

    /** Indica se a propriedade ou chave existe e não é null. */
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

    /** Chama o método no objeto; null se o valor não for objeto. */
    public function __call(string $method, array $arguments): mixed
    {
        if (is_object($this->value)) {
            return $this->value->{$method}(...$arguments);
        }

        return null;
    }

    /** Indica se a chave existe (arrays e ArrayAccess). */
    public function offsetExists(mixed $offset): bool
    {
        return is_array($this->value) || $this->value instanceof ArrayAccess
            ? isset($this->value[$offset])
            : false;
    }

    /** Valor da chave; null se não existir. */
    public function offsetGet(mixed $offset): mixed
    {
        return is_array($this->value) || $this->value instanceof ArrayAccess
            ? ($this->value[$offset] ?? null)
            : null;
    }

    /** Define a chave (arrays e ArrayAccess). */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (is_array($this->value) || $this->value instanceof ArrayAccess) {
            $this->value[$offset] = $value;
        }
    }

    /** Remove a chave (arrays e ArrayAccess). */
    public function offsetUnset(mixed $offset): void
    {
        if (is_array($this->value) || $this->value instanceof ArrayAccess) {
            unset($this->value[$offset]);
        }
    }
}
