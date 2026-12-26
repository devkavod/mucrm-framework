<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\eloquent\model;

/**
 * Model for personal API access tokens (table `api_tokens`).
 *
 * It ships with the framework: the app does not need to create it. Only the hash of the token
 * is stored here; the token text exists only when it is created (new_access_token).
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
     * No conversion: values stay as they come from the database. abilities is a JSON text, read by
     * can() and get_abilities().
     */
    protected $casts = [];

    protected $hidden = [
        'token',
    ];

    /**
     * List of what this token is allowed to do.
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
     * Finds a token by the SHA-256 hash of its text.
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
     * Whether the token has this ability ('*' allows everything).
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
     * The owner of the token (a user, for example), read from the database.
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
