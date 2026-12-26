<?php

namespace MUCRM\engine\support;

use ArrayAccess;

/**
 * Wraps a value that may be null. Returned by the optional() helper.
 *
 * Reading a property, key, or method on null returns null instead of an error:
 *
 *   optional(auth())->name;          // null when nobody is logged in
 *   optional($team)->get_members();  // null when $team is null
 *   optional($row)['score'];         // null when $row is null
 */
class optional implements ArrayAccess
{
    /** @param mixed $value Wrapped value (may be null). */
    public function __construct(private mixed $value)
    {
    }

    /** Object property or array key; null when it is missing. */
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

    /** Whether the property or key exists and is not null. */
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

    /** Calls the method on the object; null when the value is not an object. */
    public function __call(string $method, array $arguments): mixed
    {
        if (is_object($this->value)) {
            return $this->value->{$method}(...$arguments);
        }

        return null;
    }

    /** Whether the key exists (arrays and ArrayAccess). */
    public function offsetExists(mixed $offset): bool
    {
        return is_array($this->value) || $this->value instanceof ArrayAccess
            ? isset($this->value[$offset])
            : false;
    }

    /** Value at the key; null when it is missing. */
    public function offsetGet(mixed $offset): mixed
    {
        return is_array($this->value) || $this->value instanceof ArrayAccess
            ? ($this->value[$offset] ?? null)
            : null;
    }

    /** Sets the key (arrays and ArrayAccess). */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (is_array($this->value) || $this->value instanceof ArrayAccess) {
            $this->value[$offset] = $value;
        }
    }

    /** Removes the key (arrays and ArrayAccess). */
    public function offsetUnset(mixed $offset): void
    {
        if (is_array($this->value) || $this->value instanceof ArrayAccess) {
            unset($this->value[$offset]);
        }
    }
}
