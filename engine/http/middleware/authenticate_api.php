<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\auth\token_manager;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\eloquent\container;

/**
 * Lets an API request through only with a valid token (Authorization: Bearer).
 *
 * Answers 401 when the token is missing, invalid, or expired. With a valid token, its user is
 * available in request()->user().
 *
 * The application extends this class only to set the alias, for example
 * in app/http/middlewares/authenticate_api.php:
 *
 *   class authenticate_api extends \MUCRM\engine\http\middleware\authenticate_api
 *   {
 *       protected string $alias = 'auth:api';
 *   }
 */
class authenticate_api extends middleware
{
    /**
     * Checks the token and puts its user in request()->user().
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

    /** The token_manager, which finds and checks tokens. */
    protected function tokens(): token_manager
    {
        $manager = container::get('auth.tokens');

        if (!$manager instanceof token_manager) {
            throw new \RuntimeException('token_manager não registrado (AuthServiceProvider).');
        }

        return $manager;
    }

    /**
     * Answers 401 and ends the request.
     *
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
