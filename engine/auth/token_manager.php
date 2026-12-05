<?php

namespace MUCRM\engine\auth;

use DateTimeInterface;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\relations\collection;

/**
 * Gerenciador central dos tokens de acesso pessoal da API: cria, valida,
 * revoga e mantém em cache os tokens Bearer.
 *
 * Registrado no container como `auth.tokens` pelo auth_service_provider.
 */
class token_manager
{
    /**
     * Cria um personal access token para o tokenable.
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
     * Localiza token pelo plain text Bearer (faz hash SHA-256).
     */
    public function find_by_plain_text(string $plain): ?PersonalAccessToken
    {
        if ($plain === '') {
            return null;
        }

        return $this->find_by_hash(hash('sha256', $plain));
    }

    /**
     * Localiza token pelo hash SHA-256.
     */
    public function find_by_hash(string $hash): ?PersonalAccessToken
    {
        return personal_access_token::find_by_token_hash($hash);
    }

    /**
     * Localiza token pelo ID.
     */
    public function find_by_id(int|string $id): ?PersonalAccessToken
    {
        return personal_access_token::find($id);
    }

    /**
     * Lista tokens do tokenable.
     */
    public function tokens_for(model $tokenable): Collection
    {
        return personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->get();
    }

    /**
     * Revoga todos os tokens do tokenable.
     */
    public function revoke_all(model $tokenable): bool
    {
        $tokens = personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->get();

        foreach ($tokens as $token) {
            $this->invalidate_cache($token);
        }

        return personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->destroy();
    }

    /**
     * Revoga tokens pelo nome.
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

        return personal_access_token::where('tokenable_type', $tokenable::class)
            ->where('tokenable_id', (string) $tokenable->{$tokenable->get_primary_key()})
            ->where('name', $name)
            ->destroy();
    }

    /**
     * Invalida o cache de validação / touch de um token.
     * A chave de cache usa o hash SHA-256 já persistido na coluna `token`.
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
     * Atualiza last_used_at com throttle via cache (evita UPDATE a cada request).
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
