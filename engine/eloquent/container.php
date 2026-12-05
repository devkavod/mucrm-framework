<?php

namespace MUCRM\engine\eloquent;

/**
 * Gerencia o registro e a recuperação de dependências globais (Service container).
 * Utilizado para armazenar instâncias de banco de dados, configurações e serviços.
 *
 * @package App\mucrm\engine\eloquent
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
     * Registra um serviço ou valor no container.
     *
     * @param string $id Identificador único (ex: 'db', 'config').
     * @param mixed $value A instância ou valor a ser armazenado.
     * @return void
     */
    public static function set(string $id, $value)
    {
        self::$entries[$id] = $value;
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
        return self::$entries[$id] ?? $default;
    }

    /**
     * Verifica se um serviço ou valor existe no container.
     *
     * @param string $id Identificador único.
     * @return bool
     */
    public static function has(string $id): bool
    {
        return isset(self::$entries[$id]);
    }
}
