<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait has_events
 *
 * Fornece o ecossistema de eventos do ciclo de vida dos Models (creating, created,
 * saving, saved, updating, updated, deleting, deleted).
 *
 * @property-read array $attributes
 * @property-read array $original
 * @property-read array $relations
 * @property-read bool $suppressEvents
 * @property-read array $bootedModels
 * @property array $events
 * @property-read int $cacheTTL
 * @property array $modelCache
 */
trait has_events
{
    /**
     * Dispara um evento do modelo.
     *
     * @param string $event Nome do evento.
     * @return bool
     */
    protected function fire_event(string $event): bool
    {
        if ($this->suppressEvents) {
            return true;
        }

        $class = static::class;

        if (!empty(static::$events[$class][$event])) {
            foreach (static::$events[$class][$event] as $callback) {
                $result = $callback($this);

                if ($result === false) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Registra um callback para um evento do modelo.
     *
     * @param string $event Nome do evento.
     * @param callable $callback Callback a ser executado.
     * @return void
     */
    protected static function register_event(string $event, callable $callback)
    {
        $class = static::class;

        static::$events[$class][$event][] = $callback;
    }

    /**
     * Registra um evento 'creating'.
     *
     * @param callable $callback Função de callback.
     * @return void
     */
    public static function creating($callback)
    {
        static::register_event('creating', $callback);
    }

    /**
     * Registra um evento 'created'.
     *
     * @param callable $callback Função de callback.
     * @return void
     */
    public static function created($callback)
    {
        static::register_event('created', $callback);
    }

    /**
     * Registra um evento 'updating'.
     *
     * @param callable $callback Função de callback.
     * @return void
     */
    public static function updating($callback)
    {
        static::register_event('updating', $callback);
    }

    /**
     * Registra um evento 'updated'.
     *
     * @param callable $callback Função de callback.
     * @return void
     */
    public static function updated($callback)
    {
        static::register_event('updated', $callback);
    }

    /**
     * Registra um evento 'saving'.
     *
     * @param callable $callback Função de callback.
     * @return void
     */
    public static function saving($callback)
    {
        static::register_event('saving', $callback);
    }

    /**
     * Registra um evento 'saved'.
     *
     * @param callable $callback Função de callback.
     * @return void
     */
    public static function saved($callback)
    {
        static::register_event('saved', $callback);
    }

    /**
     * Registra um evento 'deleting'.
     *
     * @param callable $callback Função de callback.
     * @return void
     */
    public static function deleting($callback)
    {
        static::register_event('deleting', $callback);
    }

    /**
     * Registra um evento 'deleted'.
     *
     * @param callable $callback Função de callback.
     * @return void
     */
    public static function deleted($callback)
    {
        static::register_event('deleted', $callback);
    }

    /**
     * Inicializa a classe se ainda não tiver sido inicializada ("booted").
     *
     * Detecta automaticamente métodos boot{TraitName}() em todas as traits
     * utilizadas pelo model e os executa uma única vez por classe.
     *
     * @return void
     */
    protected static function boot_if_not_booted()
    {
        $class = static::class;

        if (!isset(static::$bootedModels[$class])) {
            static::$bootedModels[$class] = true;

            // Boot de todas as traits (boot{TraitName})
            static::boot_traits();

            // Callback customizado do model (se definido)
            if (method_exists($class, 'booted')) {
                $class::booted();
            }
        }
    }

    /**
     * Executa os métodos boot{TraitName}() de todas as traits usadas pelo model.
     *
     * Itera recursivamente sobre as traits da classe (incluindo traits de traits)
     * e chama qualquer método estático que siga a convenção boot{TraitName}.
     *
     * @return void
     */
    protected static function boot_traits(): void
    {
        $class = static::class;

        foreach (static::class_uses_recursive($class) as $trait) {
            $traitBaseName = basename(str_replace('\\', '/', $trait));
            $method        = 'boot' . $traitBaseName;

            if (method_exists($class, $method)) {
                forward_static_call([$class, $method]);
            }
        }
    }

    /**
     * Retorna todas as traits usadas por uma classe, incluindo traits de traits (recursivo).
     *
     * @param string $class Nome completo da classe.
     * @return array Lista de FQCNs das traits.
     */
    protected static function class_uses_recursive(string $class): array
    {
        $results = [];

        foreach (array_reverse(class_parents($class) ?: []) as $parent) {
            $results = array_merge($results, static::trait_uses_recursive($parent));
        }

        $results = array_merge($results, static::trait_uses_recursive($class));

        return array_unique($results);
    }

    /**
     * Retorna todas as traits usadas por uma classe/trait, recursivamente.
     *
     * @param string $trait Nome completo da classe ou trait.
     * @return array Lista de FQCNs das traits.
     */
    protected static function trait_uses_recursive(string $trait): array
    {
        $traits = class_uses($trait) ?: [];

        foreach ($traits as $t) {
            $traits = array_merge($traits, static::trait_uses_recursive($t));
        }

        return $traits;
    }
}
