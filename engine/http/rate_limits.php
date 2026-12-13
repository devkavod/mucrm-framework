<?php

namespace MUCRM\engine\http;

use Closure;
use InvalidArgumentException;

/**
 * Limitadores com nome, usados como throttle:{nome} nas rotas.
 *
 * Declarados em app/http/rate_limits.php (php mucrm publish:rate-limits):
 *
 *   return [
 *       'api'     => rate_limit::per_minute(60),
 *       'login'   => rate_limit::per_minute(5)->by_ip(),
 *       'reports' => fn () => request()->user()?->is_admin ? rate_limit::none() : rate_limit::per_minute(10),
 *       'uploads' => [rate_limit::per_minute(10), rate_limit::per_day(200)],
 *   ];
 *
 * Também dá para declarar em código: rate_limits::define('api', rate_limit::per_minute(60)).
 */
final class rate_limits
{
    /** @var array<string, rate_limit|list<rate_limit>|Closure> */
    private static array $limiters = [];

    private static bool $loaded = false;

    /**
     * Declara (ou troca) um limitador.
     *
     * @param rate_limit|list<rate_limit>|Closure $limit Um limite, vários (todos valem) ou uma
     *                                                   função que devolve isso por requisição.
     */
    public static function define(string $name, rate_limit|array|Closure $limit): void
    {
        self::load();

        self::$limiters[$name] = $limit;
    }

    /** Se o nome foi declarado. */
    public static function has(string $name): bool
    {
        self::load();

        return isset(self::$limiters[$name]);
    }

    /**
     * Limites do nome para esta requisição.
     *
     * @return list<rate_limit>
     *
     * @throws InvalidArgumentException Nome não declarado ou definição inválida.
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
     * Lê app/http/rate_limits.php uma vez por processo.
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
            // O que foi declarado em código antes da leitura vence o arquivo.
            self::$limiters = self::$limiters + $declared;
        }
    }

    /** Testes: esquece os limitadores e lê o arquivo de novo na próxima vez. */
    public static function flush_for_test(): void
    {
        self::$limiters = [];
        self::$loaded   = false;
    }
}
