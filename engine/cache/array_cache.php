<?php

namespace MUCRM\engine\cache;

use Closure;
use MUCRM\engine\support\clock;

/**
 * Store de cache em memória (testes / cache_fake). Respeita o clock do motor.
 */
final class array_cache implements store
{
    private string $namespace;

    /** @var array<string, array{expires: int, content: mixed}> */
    private array $items = [];

    public function __construct(string $namespace = 'default')
    {
        $this->namespace = strtolower(trim($namespace)) ?: 'default';
    }

    public function get_namespace(): string
    {
        return $this->namespace;
    }

    public function set(string $key, $value, int $minutes = 1)
    {
        $this->set_seconds($key, $value, max(1, $minutes) * 60);
    }

    public function set_seconds(string $key, $value, int $seconds = 1): void
    {
        $this->items[$key] = [
            'expires' => clock::now() + max(1, $seconds),
            'content' => $value,
        ];
    }

    public function put(string $key, $value, int $minutes = 1): void
    {
        $this->set($key, $value, $minutes);
    }

    public function get($key)
    {
        $key = (string) $key;

        if (!isset($this->items[$key])) {
            return null;
        }

        if (clock::now() > $this->items[$key]['expires']) {
            unset($this->items[$key]);

            return null;
        }

        return $this->items[$key]['content'];
    }

    public function increment(string $key, int $minutes = 1): int
    {
        return $this->increment_seconds($key, max(1, $minutes) * 60);
    }

    public function increment_seconds(string $key, int $seconds = 1): int
    {
        $current = $this->get($key);
        $next    = (int) $current + 1;
        $this->set_seconds($key, $next, max(1, $seconds));

        return $next;
    }

    public function remember(string $key, int $minutes, Closure $callback)
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        $value = $callback();
        $this->set($key, $value, $minutes);

        return $value;
    }

    public function forget($key)
    {
        unset($this->items[(string) $key]);
    }

    public function add_seconds(string $key, $value, int $seconds = 1): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }

        $this->set_seconds($key, $value, $seconds);

        return true;
    }

    public function flush(): void
    {
        $this->items = [];
    }
}
