<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\eloquent\model;

/**
 * Model dos tokens de acesso pessoal da API (tabela `mucrm_api_tokens`).
 *
 * Faz parte da infraestrutura do engine: a aplicação não precisa declará-lo.
 * O token em texto puro só existe no momento da criação (new_access_token);
 * aqui fica apenas o hash.
 *
 * @property int         $id
 * @property string      $tokenable_type
 * @property string      $tokenable_id
 * @property string      $name
 * @property string      $token
 * @property string|null $abilities
 * @property string|null $last_used_at
 * @property string|null $expires_at
 * @property string      $created_at
 */
class personal_access_token extends model
{
    protected string $table = 'mucrm_api_tokens';

    protected string $primaryKey = 'id';

    protected bool $timestamps = false;

    protected array $guarded = [];

    /**
     * Mantém scalars no attributes para insert/update PDO.
     * abilities é JSON string; decode em can() / get_abilities().
     */
    protected $casts = [];

    protected $hidden = [
        'token',
    ];

    /**
     * Abilities decodificadas.
     */
    public function get_abilities(): array
    {
        $abilities = $this->abilities ?? null;

        if (is_array($abilities)) {
            return $abilities;
        }

        if (is_string($abilities) && $abilities !== '') {
            return json_decode($abilities, true) ?: [];
        }

        return [];
    }

    /**
     * Localiza um token pelo hash SHA-256 do plain text.
     */
    public static function find_by_token_hash(string $hash): ?self
    {
        return static::where('token', $hash)->first();
    }

    /**
     * Verifica se o token expirou.
     */
    public function is_expired(): bool
    {
        if (empty($this->expires_at)) {
            return false;
        }

        $expires = $this->expires_at;

        if ($expires instanceof \DateTimeInterface) {
            return $expires->getTimestamp() < time();
        }

        return strtotime((string) $expires) < time();
    }

    /**
     * Verifica se o token possui a ability informada.
     */
    public function can(string $ability): bool
    {
        $abilities = $this->get_abilities();

        if (in_array('*', $abilities, true)) {
            return true;
        }

        return in_array($ability, $abilities, true);
    }

    /**
     * Resolve a entidade tokenable (User, etc).
     */
    public function resolve_tokenable(): ?object
    {
        $type = $this->tokenable_type;
        $id   = $this->tokenable_id;

        if (!$type || !class_exists($type) || $id === null || $id === '') {
            return null;
        }

        return $type::find($id);
    }
}
