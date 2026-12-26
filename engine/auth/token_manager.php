<?php

namespace MUCRM\engine\auth;

use DateTimeInterface;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\engine\schema\schema;
use MUCRM\engine\websocket\websocket;

/**
 * Creates, checks, deletes and caches API access tokens (Bearer).
 *
 * Registered in the container as `auth.tokens` by auth_service_provider.
 */
class token_manager
{
    /**
     * Creates an API token for its owner ($tokenable: a user, for example).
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
     * Finds a token by its text, as it comes in the Authorization header (it is turned into the hash).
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
     * The owner's tokens.
     */
    public function tokens_for(model $tokenable): Collection
    {
        return personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->get();
    }

    /**
     * Deletes every token of the owner.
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
     * Deletes the owner's tokens with the given name.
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

    /**
     * Deletes the user's tokens, except $keep. Does nothing in an app that never created the
     * api_tokens table: the user model may have the trait without using the API.
     */
    public function revoke_others(model $tokenable, ?personal_access_token $keep = null): int
    {
        if (!schema::has_table((new personal_access_token())->get_table())) {
            return 0;
        }

        $revoked = 0;

        foreach ($this->tokens_for($tokenable) as $token) {
            if ($keep !== null && (string) $token->id === (string) $keep->id) {
                continue;
            }

            personal_access_token::where('id', $token->id)->destroy();
            $this->invalidate_cache($token);
            $revoked++;
        }

        $this->refresh_connections($tokenable, $revoked);

        return $revoked;
    }

    /** Connected apps that lost their token stop receiving WebSocket notifications too. */
    private function refresh_connections(model $tokenable, int $revoked): void
    {
        if ($revoked > 0) {
            websocket::refresh($tokenable);
        }
    }

    /**
     * Removes a token from the cache, so the next request reads it from the database.
     * The cache key is the SHA-256 hash stored in the `token` column.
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
     * Updates last_used_at, at most once every auth.last_used_throttle_minutes (default 5), so
     * the database is not written on every request.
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
