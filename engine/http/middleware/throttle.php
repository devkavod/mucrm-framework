<?php

namespace MUCRM\engine\http\middleware;

use InvalidArgumentException;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;
use MUCRM\engine\http\rate_limit;
use MUCRM\engine\http\rate_limits;
use MUCRM\engine\http\status;
use MUCRM\engine\http\trusted_proxy;

/**
 * Middleware throttle: limits how many requests each signed-in user (or IP) can make.
 *
 *   uri::group(['middleware' => ['throttle:60,1']], function () { ... });   // 60 per minute
 *   uri::post('/login', [login_handler::class, 'store'])->middleware('throttle:login');
 *
 * throttle:{max},{minutes} or throttle:{name} (app/http/rate_limits.php). Each signed-in user
 * has their own counter; without a login, it counts by the visitor's real IP. The counter stays
 * in the cache (system.cache.default). With Redis or a shared disk, all the servers use the same
 * counter.
 *
 * Every response carries X-RateLimit-Limit and X-RateLimit-Remaining. Over the limit: 429
 * with Retry-After and X-RateLimit-Reset (JSON { message } on the API, the error page on the site).
 */
class throttle extends middleware
{
    protected string $alias = 'throttle';

    /** Another store for the counters, used in tests. */
    private static ?store $store = null;

    /** Counts the request and answers 429 when it is over the limit. */
    public function handle(string $first = '', string $second = ''): bool
    {
        [$name, $limits] = self::limits_for($first, $second);

        $decision = self::check($name, $limits);

        self::emit_headers($decision['headers']);

        if ($decision['allowed']) {
            return true;
        }

        self::reject($decision['headers']);

        return false;
    }

    /**
     * Turns the route parameters into limits.
     *
     *   ('60', '1') → ['60,1', [per_minute(60, 1)]]
     *   ('api', '') → ['api',  limits from the api limiter]
     *
     * @return array{0: string, 1: list<rate_limit>}
     */
    public static function limits_for(string $first, string $second = ''): array
    {
        $first  = trim($first);
        $second = trim($second);

        if ($first === '') {
            throw new InvalidArgumentException("Use o middleware com o limite: 'throttle:60,1' ou 'throttle:api'.");
        }

        if (ctype_digit($first)) {
            $minutes = $second === '' ? '1' : $second;

            if (!ctype_digit($minutes) || (int) $minutes < 1) {
                throw new InvalidArgumentException("throttle:{$first},{$second}: os minutos precisam ser um número inteiro maior que zero.");
            }

            return ["{$first},{$minutes}", [rate_limit::per_minute((int) $first, (int) $minutes)]];
        }

        return [$first, rate_limits::resolve($first)];
    }

    /**
     * Counts the request against each limit and decides. With several limits, the tightest
     * one wins: the headers show whichever has the least remaining.
     *
     * @param list<rate_limit> $limits
     * @return array{allowed: bool, headers: array<string, string>}
     */
    public static function check(string $name, array $limits, ?int $now = null): array
    {
        $now     = $now ?? time();
        $store   = self::store();
        $tightest = null;

        foreach ($limits as $limit) {
            if ($limit->unlimited) {
                continue;
            }

            // The counter is for the current time window and disappears when the window ends.
            $window  = intdiv($now, $limit->decaySeconds);
            $resetAt = ($window + 1) * $limit->decaySeconds;
            $key     = 'throttle_' . sha1($name . '|' . $limit->max . '|' . $limit->decaySeconds . '|' . self::identity($limit)) . '_' . $window;

            $count     = $store->increment_seconds($key, $resetAt - $now + 1);
            $remaining = max(0, $limit->max - $count);
            $exceeded  = $count > $limit->max;

            $state = compact('limit', 'resetAt', 'remaining', 'exceeded');

            // The limit that was passed goes first; if none was, the one with fewer requests left.
            if ($tightest === null
                || ($exceeded && !$tightest['exceeded'])
                || ($exceeded === $tightest['exceeded'] && $remaining < $tightest['remaining'])) {
                $tightest = $state;
            }
        }

        if ($tightest === null) {
            return ['allowed' => true, 'headers' => []];
        }

        $headers = [
            'X-RateLimit-Limit'     => (string) $tightest['limit']->max,
            'X-RateLimit-Remaining' => (string) $tightest['remaining'],
        ];

        if ($tightest['exceeded']) {
            $headers['Retry-After']       = (string) max(1, $tightest['resetAt'] - $now);
            $headers['X-RateLimit-Reset'] = (string) $tightest['resetAt'];
        }

        return ['allowed' => !$tightest['exceeded'], 'headers' => $headers];
    }

    /**
     * Whose counter it is: 'user:{id}', 'ip:{ip}', or 'key:{value}'.
     */
    public static function identity(rate_limit $limit): string
    {
        if ($limit->by === 'custom' && $limit->key !== null) {
            $value = ($limit->key)();

            if (is_scalar($value) && (string) $value !== '') {
                return 'key:' . $value;
            }
        }

        if ($limit->by === 'auto' || $limit->by === 'user') {
            $user = self::current_user_id();

            if ($user !== null) {
                return 'user:' . $user;
            }
        }

        return 'ip:' . trusted_proxy::client_ip();
    }

    /**
     * Id of the signed-in user: from the API token (request()->user()) or from the session. It does
     * not read the user from the database.
     */
    private static function current_user_id(): ?string
    {
        if (function_exists('request')) {
            $user = request()->api_user();

            if (is_object($user)) {
                $key = method_exists($user, 'get_primary_key') ? $user->get_primary_key() : 'id';
                $id  = $user->{$key} ?? null;

                if (is_scalar($id) && (string) $id !== '') {
                    return (string) $id;
                }
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user_id']) && is_scalar($_SESSION['user_id'])) {
            return (string) $_SESSION['user_id'];
        }

        return null;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function emit_headers(array $headers): void
    {
        if (\MUCRM\engine\http\headers::sent()) {
            return;
        }

        foreach ($headers as $name => $value) {
            \MUCRM\engine\http\headers::set($name . ': ' . $value);
        }
    }

    /**
     * 429 response: JSON on the API and on JSON requests, the error page on the site.
     *
     * @param array<string, string> $headers
     */
    private static function reject(array $headers): void
    {
        $message = 'Muitas requisições. Tente de novo em ' . ($headers['Retry-After'] ?? '1') . ' segundo(s).';

        // The API (/api/...) and requests that expect JSON get JSON; the site gets the error page.
        $wantsJson = \MUCRM\engine\support\url_manager::is_api_path()
            || (function_exists('request') && request()->expects_json());

        if (!\MUCRM\engine\http\headers::sent()) {
            status::send(429);

            if ($wantsJson) {
                \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
            }
        }

        if ($wantsJson) {
            echo json_encode(['message' => $message], JSON_UNESCAPED_UNICODE);

            return;
        }

        echo \MUCRM\engine\template\view::render_error(429, ['error' => 429, 'message' => $message]);
    }

    private static function store(): store
    {
        return self::$store ?? cache_manager::store('throttle');
    }

    /** Tests: swaps the counter store (null goes back to the 'throttle' cache). */
    public static function use_store(?store $store): void
    {
        self::$store = $store;
    }
}
