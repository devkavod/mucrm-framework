<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\token_manager;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\eloquent\container;

/**
 * Autentica requisições da API pelo token Bearer.
 *
 * Responde 401 quando o token falta, é inválido ou expirou; caso contrário,
 * injeta o usuário dono do token em request()->user().
 *
 * A aplicação estende esta classe apenas para definir o alias, por exemplo
 * em app/http/middlewares/authenticate_api.php:
 *
 *   class authenticate_api extends \MUCRM\engine\http\middleware\authenticate_api
 *   {
 *       protected string $alias = 'auth:api';
 *   }
 */
class authenticate_api extends middleware
{
    /**
     * Valida o Bearer token e injeta o usuário autenticado em request()->user().
     */
    public function handle(): bool
    {
        $plain = request()->bearer_token();

        if ($plain === null || $plain === '') {
            $this->unauthenticated();

            return false;
        }

        $tokens = $this->tokens();

        $hash       = hash('sha256', $plain);
        $cacheStore = (string) config('auth.cache_store', 'api_tokens');
        $cacheTtl   = (int) config('auth.cache_ttl_minutes', 5);
        $cacheKey   = 'token:' . $hash;

        $cache = cache_manager::store($cacheStore);

        /** @var array|null $cached */
        $cached = $cache->get($cacheKey);

        $token = null;

        if (is_array($cached) && isset($cached['id'])) {
            $token = $tokens->find_by_id($cached['id']);
        }

        if (!$token) {
            $token = $tokens->find_by_hash($hash);

            if ($token) {
                $cache->put($cacheKey, [
                    'id'             => $token->id,
                    'tokenable_type' => $token->tokenable_type,
                    'tokenable_id'   => $token->tokenable_id,
                ], $cacheTtl);
            }
        }

        if (!$token || $token->is_expired()) {
            $cache->forget($cacheKey);
            $this->unauthenticated();

            return false;
        }

        $user = $token->resolve_tokenable();

        if (!$user) {
            $cache->forget($cacheKey);
            $this->unauthenticated();

            return false;
        }

        if (method_exists($user, 'with_access_token')) {
            $user->with_access_token($token);
        }

        request()->set_user($user);
        $tokens->touch_last_used($token);

        return true;
    }

    protected function tokens(): token_manager
    {
        $manager = container::get('auth.tokens');

        if (!$manager instanceof token_manager) {
            throw new \RuntimeException('token_manager não registrado (AuthServiceProvider).');
        }

        return $manager;
    }

    /**
     * @return never
     */
    protected function unauthenticated(): never
    {
        request()->json([
            'success' => false,
            'code'    => 401,
            'error'   => 'Unauthenticated',
        ], 401);
    }
}
