<?php

namespace MUCRM\engine\inertia\props;

/**
 * The client appends the new value to what it already has, instead of replacing
 * it (infinite pagination, feeds). deep_merge() also merges nested objects.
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
