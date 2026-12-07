<?php

namespace MUCRM\engine\inertia\props;

/**
 * Base das props especiais do Inertia: guarda um valor ou uma closure,
 * que só é executada quando a prop entra na resposta.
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
