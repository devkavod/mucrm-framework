<?php

namespace MUCRM\engine\inertia\props;

/**
 * The client appends the value to what the page already has (infinite scroll).
 *
 *   'posts' => inertia()->merge(fn () => post::paginate(20)->items())
 */
final class merge_prop extends prop
{
    use mergeable;

    public function __construct(mixed $value)
    {
        parent::__construct($value);
        $this->merge = true;
    }
}
