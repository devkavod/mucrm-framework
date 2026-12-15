<?php

namespace MUCRM\engine\inertia\props;

/**
 * Base for Inertia's special props: holds a value or a closure, which runs
 * only when the prop is included in the response.
 */
abstract class prop
{
    public function __construct(protected mixed $value)
    {
    }

    public function resolve(): mixed
    {
        return $this->value instanceof \Closure ? ($this->value)() : $this->value;
    }
}
