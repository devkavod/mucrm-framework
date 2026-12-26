<?php

namespace MUCRM\engine\inertia\props;

/**
 * Base of the special props. Holds a value or a closure; the closure runs only when the prop
 * is really sent.
 */
abstract class prop
{
    public function __construct(protected mixed $value)
    {
    }

    /** The value of the prop (runs the closure, if it is one). */
    public function resolve(): mixed
    {
        return $this->value instanceof \Closure ? ($this->value)() : $this->value;
    }
}
