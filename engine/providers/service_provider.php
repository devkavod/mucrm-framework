<?php

namespace MUCRM\engine\providers;

/**
 * Base of the service providers: classes that prepare services when the framework starts.
 *
 * register() runs first and only registers the services in the container;
 * boot() runs after every provider has registered (optional).
 */
abstract class service_provider
{
    /**
     * Registers the services in the container.
     */
    abstract public function register(): void;

    /**
     * Runs after the register() of every provider, so all the services already exist.
     */
    public function boot(): void
    {
    }
}
