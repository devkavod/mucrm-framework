<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\eloquent\model;

/**
 * Model for personal API access tokens (table `api_tokens`).
 *
 * Part of the engine infrastructure: the application does not need to declare it.
 * The plaintext token exists only at creation time (new_access_token);
 * only the hash is stored here.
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
    protected string $table = 'api_tokens';

    protected string $primaryKey = 'id';

    protected bool $timestamps = false;

    protected array $guarded = [];

    /**
     * Keeps scalars in attributes for PDO insert/update.
     * abilities is a JSON string; decoded in can() / get_abilities().
     */
    protected $casts = [];

    protected $hidden = [
        'token',
    ];

    /**
     * Decoded abilities.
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
     * Finds a token by the SHA-256 hash of the plaintext.
     */
    public static function find_by_token_hash(string $hash): ?self
    {
        return static::where('token', $hash)->first();
    }

    /**
     * Whether the token has expired.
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
     * Whether the token has the given ability.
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
     * Resolves the tokenable entity (User, and so on).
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
