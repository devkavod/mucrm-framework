<?php

namespace MUCRM\engine\auth;

/**
 * Token recém-criado, devolvido por token_manager::create().
 *
 * É o único momento em que o token em texto puro está disponível: no banco fica
 * apenas o hash. Entregue $token->plainTextToken (ou to_array()) ao cliente.
 */
class new_access_token
{
    /**
     * @param personal_access_token $accessToken    Registro salvo no banco.
     * @param string                $plainTextToken Token em texto puro.
     */
    public function __construct(
        public readonly personal_access_token $accessToken,
        public readonly string $plainTextToken
    ) {
    }

    /**
     * Dados para a resposta JSON: token, name, abilities e expires_at.
     */
    public function to_array(): array
    {
        $abilities = $this->accessToken->get_abilities();

        return [
            'token'      => $this->plainTextToken,
            'name'       => $this->accessToken->name,
            'abilities'  => $abilities,
            'expires_at' => $this->accessToken->expires_at,
        ];
    }

    /**
     * O token em texto puro.
     */
    public function __toString(): string
    {
        return $this->plainTextToken;
    }
}
