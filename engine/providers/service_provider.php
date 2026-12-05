<?php

namespace MUCRM\engine\providers;

/**
 * Classe base dos Service Providers da Engine MUCRM.
 *
 * register() — binds no container (antes de boot)
 * boot()     — lógica pós-registro (opcional)
 *
 * @package App\mucrm\engine\providers
 */
abstract class service_provider
{
    /**
     * Registra bindings e serviços no container.
     */
    abstract public function register(): void;

    /**
     * Executado após todos os providers terem chamado register().
     */
    public function boot(): void
    {
    }
}
