<?php

namespace MUCRM\engine\http;

use Closure;

/**
 * A limit of requests: how many in a period, and for whom they are counted.
 *
 *   rate_limit::per_minute(60);              // 60 per minute, per signed-in user (or IP)
 *   rate_limit::per_minute(5)->by_ip();      // login: always by IP
 *   rate_limit::per_hour(20)->by_user();     // counts the signed-in user; anonymous, by IP
 *   rate_limit::per_day(1000)->by(fn () => request()->header('X-Partner-Id'));
 *   rate_limit::none();                       // no limit
 *
 * The period follows the clock: 60 per minute means 60 during 10:41 and another 60 during 10:42.
 */
final class rate_limit
{
    /**
     * @param int          $max          Requests per window (0 with $unlimited).
     * @param int          $decaySeconds Window size, in seconds.
     * @param string       $by           'auto' (user, otherwise IP), 'ip', 'user', or 'custom'.
     * @param Closure|null $key          With 'custom': returns the counter key.
     * @param bool         $unlimited    rate_limit::none().
     */
    private function __construct(
        public readonly int $max,
        public readonly int $decaySeconds,
        public readonly string $by = 'auto',
        public readonly ?Closure $key = null,
        public readonly bool $unlimited = false,
    ) {
    }

    /** $max requests every $seconds seconds. */
    public static function per_second(int $max, int $seconds = 1): self
    {
        return new self(max(1, $max), max(1, $seconds));
    }

    /** $max requests every $minutes minutes. */
    public static function per_minute(int $max, int $minutes = 1): self
    {
        return new self(max(1, $max), max(1, $minutes) * 60);
    }

    /** $max requests every $hours hours. */
    public static function per_hour(int $max, int $hours = 1): self
    {
        return new self(max(1, $max), max(1, $hours) * 3600);
    }

    /** $max requests every $days days. */
    public static function per_day(int $max, int $days = 1): self
    {
        return new self(max(1, $max), max(1, $days) * 86400);
    }

    /** No limit (useful on a named limiter that lets some users through). */
    public static function none(): self
    {
        return new self(0, 1, 'auto', null, true);
    }

    /** Always counts by IP (the visitor's real one, even behind a proxy on the trusted list). */
    public function by_ip(): self
    {
        return new self($this->max, $this->decaySeconds, 'ip', null, $this->unlimited);
    }

    /** Counts by signed-in user; without a login, by IP. This is the default. */
    public function by_user(): self
    {
        return new self($this->max, $this->decaySeconds, 'user', null, $this->unlimited);
    }

    /**
     * Custom key: the function returns the identifier (partner id, company id...).
     * Empty or null falls back to the IP.
     */
    public function by(Closure $key): self
    {
        return new self($this->max, $this->decaySeconds, 'custom', $key, $this->unlimited);
    }
}
