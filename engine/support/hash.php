<?php

namespace MUCRM\engine\support;

/**
 * Hash de senhas (password_hash / password_verify).
 *
 *   $user->password = hash::make($password);
 *
 *   if (hash::check($password, $user->password)) { ... }
 */
class hash
{
    /**
     * Algoritmo de hash padrão.
     * O PASSWORD_DEFAULT atualmente usa o Bcrypt no PHP.
     *
     * @var int|string
     */
    public const PASSWORD_ALGORITHM = PASSWORD_DEFAULT;

    /**
     * Cria um hash seguro a partir de uma string.
     * Ex.: hash::make('senha123')
     *
     * @param string $value
     * @param array $options Opções extras como 'cost' (custo de processamento)
     * @return string
     */
    public static function make(string $value, array $options = []): string
    {
        return password_hash($value, self::PASSWORD_ALGORITHM, $options);
    }

    /**
     * Verifica se a senha em texto plano corresponde ao hash.
     * Ex.: hash::check('senha123', $hashSalvoNoBanco)
     *
     * @param string $value A senha digitada pelo usuário
     * @param string $hashedValue O hash salvo no banco
     * @return bool
     */
    public static function check(string $value, string $hashedValue): bool
    {
        return password_verify($value, $hashedValue);
    }

    /**
     * Verifica se o hash precisa ser refeito.
     * Isso é útil caso você mude o algoritmo padrão do servidor ou aumente o custo (cost) no futuro.
     * Ex.: hash::needs_rehash($hashSalvoNoBanco)
     *
     * @param string $hashedValue
     * @param array $options
     * @return bool
     */
    public static function needs_rehash(string $hashedValue, array $options = []): bool
    {
        return password_needs_rehash($hashedValue, self::PASSWORD_ALGORITHM, $options);
    }
}
