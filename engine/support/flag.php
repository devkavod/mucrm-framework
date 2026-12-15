<?php

namespace MUCRM\engine\support;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Feature flags: on, off, or on for a stable fraction of keys.
 * The live value comes from the store (file/redis); the app definition is only the default.
 *
 *   $flags = app('flag');
 *   $flags->define('checkout_v2', false);
 *   $flags->define('novo_dashboard', ['default' => false, 'ratio' => 0.1]);
 *
 *   if (flag('checkout_v2')) { ... }
 *   if (flag('novo_dashboard', $userId)) { ... }  // same key → same answer
 *
 *   $flags->activate('checkout_v2');
 *   $flags->deactivate('checkout_v2');
 *   $flags->ratio('novo_dashboard', 0.25);
 */
final class flag
{
    private store $store;

    /** @var array<string, array{default: bool, ratio: float|null}> */
    private array $definitions = [];

    public function __construct(?store $store = null)
    {
        $this->store = $store ?? cache_manager::store('flags');
    }

    public function set_store(store $store): void
    {
        $this->store = $store;
    }

    public function flush_definitions(): void
    {
        $this->definitions = [];
    }

    /**
     * Declares the flag's default in the app (does not write to the store).
     *
     * @param bool|array{default?: bool, ratio?: float|null} $options
     */
    public function define(string $name, bool|array $options = false): void
    {
        if (is_bool($options)) {
            $this->definitions[$name] = ['default' => $options, 'ratio' => null];

            return;
        }

        $ratio = $options['ratio'] ?? null;

        $this->definitions[$name] = [
            'default' => (bool) ($options['default'] ?? false),
            'ratio'   => $ratio === null ? null : max(0.0, min(1.0, (float) $ratio)),
        ];
    }

    public function active(string $name, string|int|null $for = null): bool
    {
        $stored = $this->store->get($this->cache_key($name));
        $def    = $this->definitions[$name] ?? ['default' => false, 'ratio' => null];

        if ($stored === true || $stored === false) {
            return $stored;
        }

        $ratio = null;

        if (is_array($stored) && array_key_exists('ratio', $stored)) {
            $ratio = max(0.0, min(1.0, (float) $stored['ratio']));
        } elseif ($def['ratio'] !== null) {
            $ratio = $def['ratio'];
        }

        if ($ratio !== null) {
            return $this->bucket($name, $for) < ($ratio * 100.0);
        }

        return (bool) $def['default'];
    }

    public function activate(string $name): void
    {
        $this->store->set_seconds($this->cache_key($name), true, 315360000);
    }

    public function deactivate(string $name): void
    {
        $this->store->set_seconds($this->cache_key($name), false, 315360000);
    }

    /**
     * Turns the flag on for a 0–1 fraction of keys (stable for a given $for).
     */
    public function ratio(string $name, float $ratio): void
    {
        $ratio = max(0.0, min(1.0, $ratio));
        $this->store->set_seconds($this->cache_key($name), ['ratio' => $ratio], 315360000);
    }

    public function forget(string $name): void
    {
        $this->store->forget($this->cache_key($name));
    }

    public function cache_key(string $name): string
    {
        return 'flag:' . $name;
    }

    /**
     * Stable bucket from 0 to 99.99 for (name, key).
     */
    public function bucket(string $name, string|int|null $for = null): float
    {
        $material = $name . "\0" . (string) ($for ?? '');
        $hex      = substr(hash('sha256', $material), 0, 8);

        return (hexdec($hex) % 10000) / 100.0;
    }
}
