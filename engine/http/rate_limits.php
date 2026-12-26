<?php

namespace MUCRM\engine\http;

use Closure;
use InvalidArgumentException;

/**
 * Limits with a name, used as throttle:{name} on routes.
 *
 * Declared in app/http/rate_limits.php (php mucrm publish:rate-limits):
 *
 *   return [
 *       'api'     => rate_limit::per_minute(60),
 *       'login'   => rate_limit::per_minute(5)->by_ip(),
 *       'reports' => fn () => request()->user()?->is_admin ? rate_limit::none() : rate_limit::per_minute(10),
 *       'uploads' => [rate_limit::per_minute(10), rate_limit::per_day(200)],
 *   ];
 *
 * They can also be declared in code: rate_limits::define('api', rate_limit::per_minute(60)).
 */
final class rate_limits
{
    /** @var array<string, rate_limit|list<rate_limit>|Closure> */
    private static array $limiters = [];

    private static bool $loaded = false;

    /**
     * Declares (or replaces) a limiter.
     *
     * @param rate_limit|list<rate_limit>|Closure $limit One limit, several (all apply), or a
     *                                                   function that returns that per request.
     */
    public static function define(string $name, rate_limit|array|Closure $limit): void
    {
        self::load();

        self::$limiters[$name] = $limit;
    }

    /** Whether the name was declared. */
    public static function has(string $name): bool
    {
        self::load();

        return isset(self::$limiters[$name]);
    }

    /**
     * Limits for this name on the current request.
     *
     * @return list<rate_limit>
     *
     * @throws InvalidArgumentException Name not declared, or an invalid definition.
     */
    public static function resolve(string $name): array
    {
        self::load();

        if (!isset(self::$limiters[$name])) {
            throw new InvalidArgumentException(
                "Limitador '{$name}' não declarado. Declare em app/http/rate_limits.php (php mucrm publish:rate-limits) ou use throttle:60,1."
            );
        }

        $limit = self::$limiters[$name];

        if ($limit instanceof Closure) {
            $limit = $limit();
        }

        $limits = $limit instanceof rate_limit ? [$limit] : (array) $limit;

        foreach ($limits as $item) {
            if (!$item instanceof rate_limit) {
                throw new InvalidArgumentException("O limitador '{$name}' deve devolver rate_limit ou uma lista de rate_limit.");
            }
        }

        return array_values($limits);
    }

    /**
     * Reads app/http/rate_limits.php, only the first time.
     */
    private static function load(): void
    {
        if (self::$loaded) {
            return;
        }

        self::$loaded = true;

        $file = \MUCRM\engine\core\kernel::base_path('app/http/rate_limits.php');

        if (!is_file($file)) {
            return;
        }

        $declared = require $file;

        if (is_array($declared)) {
            // A limit declared in code before the file was read is kept.
            self::$limiters = self::$limiters + $declared;
        }
    }

    /** Tests: forgets the limiters and reads the file again next time. */
    public static function flush_for_test(): void
    {
        self::$limiters = [];
        self::$loaded   = false;
    }
}
