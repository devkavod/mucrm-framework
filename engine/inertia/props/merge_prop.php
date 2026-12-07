<?php

namespace MUCRM\engine\inertia\props;

/**
 * O cliente concatena o valor ao que a página já tem (scroll infinito).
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
