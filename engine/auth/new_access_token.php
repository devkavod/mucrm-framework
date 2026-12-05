<?php

namespace MUCRM\engine\auth;

/**
 * DTO retornado por token_manager::create() — plain text só na criação.
 *
 * @package App\mucrm\engine\auth
 */
class new_access_token
{
    public function __construct(
        public readonly personal_access_token $accessToken,
        public readonly string $plainTextToken
    ) {
    }

    /**
     * Serialização amigável para respostas JSON de API.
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

    public function __toString(): string
    {
        return $this->plainTextToken;
    }
}
