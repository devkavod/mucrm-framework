<?php

namespace MUCRM\engine\inertia\props;

/**
 * Lets a prop be added to what the page already has, instead of replacing it (a list that
 * grows on scroll). deep_merge() also joins the objects inside the value.
 */
trait mergeable
{
    protected bool $merge = false;

    protected bool $deep_merge = false;

    /** Adds the new value to the end of the old one. */
    public function merge(): static
    {
        $this->merge = true;

        return $this;
    }

    /** Like merge(), but also joins the objects inside the value. */
    public function deep_merge(): static
    {
        $this->merge      = true;
        $this->deep_merge = true;

        return $this;
    }

    /** Was merge() or deep_merge() called? */
    public function should_merge(): bool
    {
        return $this->merge;
    }

    /** Was deep_merge() called? */
    public function should_deep_merge(): bool
    {
        return $this->deep_merge;
    }
}
