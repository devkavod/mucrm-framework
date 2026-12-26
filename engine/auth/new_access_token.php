<?php

namespace MUCRM\engine\auth;

/**
 * A token just created, returned by token_manager::create().
 *
 * The token text can be read only now: the database stores only its hash, which cannot be
 * turned back into the token. Send $token->plainTextToken (or to_array()) to the client.
 */
class new_access_token
{
    /**
     * @param personal_access_token $accessToken    Row saved in the database.
     * @param string                $plainTextToken Plaintext token.
     */
    public function __construct(
        public readonly personal_access_token $accessToken,
        public readonly string $plainTextToken
    ) {
    }

    /**
     * Data for the JSON response: token, name, abilities, and expires_at.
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
     * The token text, when the object is printed.
     */
    public function __toString(): string
    {
        return $this->plainTextToken;
    }
}
