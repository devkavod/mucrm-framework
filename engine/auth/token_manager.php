<?php

namespace MUCRM\engine\auth;

use DateTimeInterface;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\engine\websocket\websocket;

/**
 * Central manager for personal API access tokens: creates, validates,
 * revokes, and caches Bearer tokens.
 *
 * Registered in the container as `auth.tokens` by auth_service_provider.
 */
class token_manager
{
    /**
     * Creates a personal access token for the tokenable.
     *
     * @param model                  $tokenable
     * @param string                 $name
     * @param array                  $abilities
     * @param DateTimeInterface|null $expiresAt
     * @return new_access_token
     */
    public function create(
        model $tokenable,
        string $name,
        array $abilities = ['*'],
        ?DateTimeInterface $expiresAt = null
    ): new_access_token {
        $prefix = (string) config('auth.token_prefix', 'mcrm_');
        $bytes  = (int) config('auth.token_bytes', 40);

        $plainTextToken = $prefix . bin2hex(random_bytes(max(16, $bytes)));
        $hashed         = hash('sha256', $plainTextToken);

        /** @var personal_access_token $token */
        $token = personal_access_token::create([
            'tokenable_type' => $tokenable::class,
            'tokenable_id'   => (string) $tokenable->{$tokenable->get_primary_key()},
            'name'           => $name,
            'token'          => $hashed,
            'abilities'      => json_encode(array_values($abilities)),
            'expires_at'     => $expiresAt?->format('Y-m-d H:i:s'),
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        return new new_access_token($token, $plainTextToken);
    }

    /**
     * Finds a token by the Bearer plaintext (hashes it with SHA-256).
     */
    public function find_by_plain_text(string $plain): ?personal_access_token
    {
        if ($plain === '') {
            return null;
        }

        return $this->find_by_hash(hash('sha256', $plain));
    }

    /**
     * Finds a token by its SHA-256 hash.
     */
    public function find_by_hash(string $hash): ?personal_access_token
    {
        return personal_access_token::find_by_token_hash($hash);
    }

    /**
     * Finds a token by id.
     */
    public function find_by_id(int|string $id): ?personal_access_token
    {
        return personal_access_token::find($id);
    }

    /**
     * Lists the tokenable's tokens.
     */
    public function tokens_for(model $tokenable): Collection
    {
        return personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->get();
    }

    /**
     * Revokes every token of the tokenable.
     */
    public function revoke_all(model $tokenable): bool
    {
        $tokens = personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->get();

        foreach ($tokens as $token) {
            $this->invalidate_cache($token);
        }

        $revoked = personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->destroy();

        $this->refresh_connections($tokenable, count($tokens));

        return $revoked;
    }

    /**
     * Revokes tokens by name.
     */
    public function revoke_by_name(model $tokenable, string $name): bool
    {
        $tokens = personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->where('name', $name)
            ->get();

        foreach ($tokens as $token) {
            $this->invalidate_cache($token);
        }

        $revoked = personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->where('name', $name)
            ->destroy();

        $this->refresh_connections($tokenable, count($tokens));

        return $revoked;
    }

    /** The app that lost its token stops receiving notifications too. */
    private function refresh_connections(model $tokenable, int $revoked): void
    {
        if ($revoked > 0) {
            websocket::refresh($tokenable);
        }
    }

    /**
     * Invalidates the validation / touch cache of a token.
     * The cache key uses the SHA-256 hash already stored in the `token` column.
     */
    public function invalidate_cache(personal_access_token $token): void
    {
        $cache = cache_manager::store((string) config('auth.cache_store', 'api_tokens'));

        if (!empty($token->token)) {
            $cache->forget('token:' . $token->token);
        }

        $cache->forget('token_touch:' . $token->id);
    }

    /**
     * Updates last_used_at with a cache throttle (avoids an UPDATE on every request).
     */
    public function touch_last_used(personal_access_token $token): void
    {
        $cacheStore      = (string) config('auth.cache_store', 'api_tokens');
        $throttleMinutes = (int) config('auth.last_used_throttle_minutes', 5);
        $touchKey        = 'token_touch:' . $token->id;

        $cache = cache_manager::store($cacheStore);

        if ($cache->get($touchKey) !== null) {
            return;
        }

        personal_access_token::where('id', $token->id)->update([
            'last_used_at' => date('Y-m-d H:i:s'),
        ]);

        $cache->put($touchKey, 1, max(1, $throttleMinutes));
    }
}
