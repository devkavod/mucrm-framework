<?php

namespace MUCRM\engine\inertia\props;

/**
 * A prop whose new value is added to what the page already has (a list that grows on scroll).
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
