<?php

namespace MUCRM\engine\inertia\props;

/**
 * O cliente concatena o valor novo ao que já tem, em vez de substituir
 * (paginação infinita, feeds). deep_merge() mescla objetos aninhados.
 */
trait mergeable
{
    protected bool $merge = false;

    protected bool $deep_merge = false;

    public function merge(): static
    {
        $this->merge = true;

        return $this;
    }

    public function deep_merge(): static
    {
        $this->merge      = true;
        $this->deep_merge = true;

        return $this;
    }

    public function should_merge(): bool
    {
        return $this->merge;
    }

    public function should_deep_merge(): bool
    {
        return $this->deep_merge;
    }
}
