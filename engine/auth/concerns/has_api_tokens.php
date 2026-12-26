<?php

namespace MUCRM\engine\auth\concerns;

use DateTimeInterface;
use MUCRM\engine\auth\{new_access_token, personal_access_token, token_manager};
use MUCRM\engine\eloquent\container;

/**
 * Adds API tokens (Bearer) to a model that can log in.
 *
 * The logic lives in the token_manager registered by auth_service_provider
 * (`auth.tokens`); the trait only exposes the methods on the model.
 *
 *   class user extends schema
 *   {
 *       use \MUCRM\engine\auth\concerns\has_api_tokens;
 *   }
 *
 *   $token = $user->create_token('mobile');   // new_access_token
 *   $user->revoke_all_tokens();
 */
trait has_api_tokens
{
    /** Token of the current request (Bearer). */
    protected ?personal_access_token $currentAccessToken = null;

    /**
     * The token_manager, which creates and checks the tokens.
     */
    protected function token_manager(): token_manager
    {
        $manager = container::get('auth.tokens');

        if (!$manager instanceof token_manager) {
            throw new \RuntimeException(
                'token_manager não registrado. Verifique AuthServiceProvider no boot.'
            );
        }

        return $manager;
    }

    /**
     * Creates an API token. The token text can be read only on the returned object: the database
     * keeps only its hash.
     */
    public function create_token(
        string $name,
        array $abilities = ['*'],
        ?DateTimeInterface $expiresAt = null
    ): new_access_token {
        return $this->token_manager()->create($this, $name, $abilities, $expiresAt);
    }

    /**
     * Creates the standard login token (name in auth.login_token_name).
     * Deletes this user's previous login token first (one API session at a time).
     * It lasts auth.login_token_ttl_days days (null = does not expire).
     */
    public function create_login_token(array $abilities = ['*']): new_access_token
    {
        $name = (string) config('auth.login_token_name', 'login');

        $this->token_manager()->revoke_by_name($this, $name);

        $expiresAt = null;
        $ttlDays   = config('auth.login_token_ttl_days');

        if ($ttlDays !== null && $ttlDays !== '' && (int) $ttlDays > 0) {
            $expiresAt = new \DateTimeImmutable('+' . (int) $ttlDays . ' days');
        }

        return $this->create_token($name, $abilities, $expiresAt);
    }

    /**
     * API logout: revokes the login token and clears the token on the current request.
     *
     * Example: request()->user()->logout();
     */
    public function logout(): bool
    {
        $name = (string) config('auth.login_token_name', 'login');

        if ($this->currentAccessToken) {
            $this->token_manager()->invalidate_cache($this->currentAccessToken);
            $this->currentAccessToken = null;
        }

        return $this->token_manager()->revoke_by_name($this, $name);
    }

    /**
     * This user's tokens.
     *
     * @return \MUCRM\engine\eloquent\relations\collection
     */
    public function tokens()
    {
        return $this->token_manager()->tokens_for($this);
    }

    /**
     * Deletes every token of this user.
     */
    public function revoke_all_tokens(): bool
    {
        return $this->token_manager()->revoke_all($this);
    }

    /**
     * Deletes this user's tokens with the given name.
     */
    public function revoke_token(string $name): bool
    {
        return $this->token_manager()->revoke_by_name($this, $name);
    }

    /**
     * Records which token was used on the current request.
     */
    public function with_access_token(personal_access_token $token): static
    {
        $this->currentAccessToken = $token;

        return $this;
    }

    /**
     * Token of the current request (when authenticated via Bearer).
     */
    public function current_access_token(): ?personal_access_token
    {
        return $this->currentAccessToken;
    }

    /**
     * Whether the current token has this ability (something the token is allowed to do).
     */
    public function token_can(string $ability): bool
    {
        if (!$this->currentAccessToken) {
            return false;
        }

        return $this->currentAccessToken->can($ability);
    }
}
