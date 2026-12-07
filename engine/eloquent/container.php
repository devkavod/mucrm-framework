<?php

namespace MUCRM\engine\eloquent;

/**
 * Gerencia o registro e a recuperação de dependências globais (Service container).
 * Utilizado para armazenar instâncias de banco de dados, configurações e serviços.
 *
 *   container::set('mailer', $mailer);                              // instância pronta
 *   container::factory('db', fn () => connection::get_instance());  // criada no primeiro get()
 */
class container
{
    /**
     * Armazena as instâncias e valores registrados.
     *
     * @var array<string, mixed>
     */
    protected static $entries = [];

    /**
     * Fábricas ainda não resolvidas.
     *
     * @var array<string, callable>
     */
    protected static $factories = [];

    /**
     * Registra um serviço ou valor no container (substitui uma fábrica com o mesmo id).
     *
     * @param string $id Identificador único (ex: 'db', 'config').
     * @param mixed $value A instância ou valor a ser armazenado.
     */
    public static function set(string $id, $value)
    {
        unset(self::$factories[$id]);

        self::$entries[$id] = $value;
    }

    /**
     * Registra uma fábrica: o serviço só é criado no primeiro get() e reaproveitado depois.
     * Ex.: a conexão com o banco só abre quando algo realmente usa o banco.
     *
     * @param string $id Identificador único.
     * @param callable $factory Cria o serviço.
     */
    public static function factory(string $id, callable $factory): void
    {
        unset(self::$entries[$id]);

        self::$factories[$id] = $factory;
    }

    /**
     * Recupera um serviço ou valor do container.
     *
     * @param string $id Identificador único.
     * @param mixed $default Valor de retorno caso o ID não exista.
     * @return mixed
     */
    public static function get(string $id, $default = null)
    {
        if (isset(self::$factories[$id]) && !array_key_exists($id, self::$entries)) {
            $factory = self::$factories[$id];

            self::$entries[$id] = $factory();
            unset(self::$factories[$id]);
        }

        return self::$entries[$id] ?? $default;
    }

    /**
     * Verifica se um serviço ou valor existe no container (sem criar fábricas pendentes).
     *
     * @param string $id Identificador único.
     * @return bool
     */
    public static function has(string $id): bool
    {
        return isset(self::$entries[$id]) || isset(self::$factories[$id]);
    }
}
