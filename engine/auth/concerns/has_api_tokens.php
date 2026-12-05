<?php

namespace MUCRM\engine\auth\concerns;

use DateTimeInterface;
use MUCRM\engine\auth\{new_access_token, personal_access_token, token_manager};
use MUCRM\engine\eloquent\container;

/**
 * Adiciona tokens de API (Bearer) a um model autenticável.
 *
 * Toda a lógica fica no token_manager registrado pelo auth_service_provider
 * (`auth.tokens`); o trait apenas expõe os métodos no model.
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
    /** Token da requisição atual (Bearer). */
    protected ?personal_access_token $currentAccessToken = null;

    /**
     * Resolve o token_manager do container.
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
     * Cria um personal access token (plain text só no retorno).
     */
    public function create_token(
        string $name,
        array $abilities = ['*'],
        ?DateTimeInterface $expiresAt = null
    ): new_access_token {
        return $this->token_manager()->create($this, $name, $abilities, $expiresAt);
    }

    /**
     * Cria o token padronizado de login (nome em auth.login_token_name).
     * Revoga o login anterior deste user (1 sessão API por vez).
     * TTL via auth.login_token_ttl_days (null = não expira).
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
     * Logout API: revoga o token de login e limpa o token da request atual.
     *
     * Uso: request()->user()->logout();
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
     * Tokens associados a este model.
     *
     * @return \MUCRM\engine\eloquent\relations\collection
     */
    public function tokens()
    {
        return $this->token_manager()->tokens_for($this);
    }

    /**
     * Revoga todos os tokens deste model.
     */
    public function revoke_all_tokens(): bool
    {
        return $this->token_manager()->revoke_all($this);
    }

    /**
     * Revoga um token pelo nome.
     */
    public function revoke_token(string $name): bool
    {
        return $this->token_manager()->revoke_by_name($this, $name);
    }

    /**
     * Define o token autenticado na requisição atual.
     */
    public function with_access_token(personal_access_token $token): static
    {
        $this->currentAccessToken = $token;

        return $this;
    }

    /**
     * Token da requisição atual (quando autenticado via Bearer).
     */
    public function current_access_token(): ?personal_access_token
    {
        return $this->currentAccessToken;
    }

    /**
     * Verifica ability no token atual.
     */
    public function token_can(string $ability): bool
    {
        if (!$this->currentAccessToken) {
            return false;
        }

        return $this->currentAccessToken->can($ability);
    }
}
