<?php

namespace MUCRM\engine\support;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Feature flags: switches that turn a feature on or off without changing the code. A flag can
 * be on for everyone, off, or on for part of the users.
 *
 * The value set by activate(), deactivate(), or ratio() is saved in the cache (file/redis)
 * and wins. define() only gives the value used until then.
 *
 *   $flags = app('flag');
 *   $flags->define('checkout_v2', false);
 *   $flags->define('novo_dashboard', ['default' => false, 'ratio' => 0.1]);   // 10% of the users
 *
 *   if (flag('checkout_v2')) { ... }
 *   if (flag('novo_dashboard', $userId)) { ... }  // the same user always gets the same answer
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

    /**
     * @param store|null $store Cache where the values are saved; null uses the 'flags' cache.
     */
    public function __construct(?store $store = null)
    {
        $this->store = $store ?? cache_manager::store('flags');
    }

    /** Changes the cache where the values are saved. */
    public function set_store(store $store): void
    {
        $this->store = $store;
    }

    /** Forgets what define() declared. The saved values stay. */
    public function flush_definitions(): void
    {
        $this->definitions = [];
    }

    /**
     * Declares a flag and the value it has until someone changes it. Saves nothing.
     *
     * @param bool|array{default?: bool, ratio?: float|null} $options true/false, or 'ratio' from 0 to 1 (0.1 = 10%).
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

    /**
     * Tells whether the flag is on. A saved value wins over define(); an unknown flag is off.
     *
     * @param string|int|null $for Who is asking (for example the user id), for flags with a ratio.
     */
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

    /** Turns the flag on for everyone and saves it. */
    public function activate(string $name): void
    {
        $this->store->set_seconds($this->cache_key($name), true, 315360000);
    }

    /** Turns the flag off for everyone and saves it. */
    public function deactivate(string $name): void
    {
        $this->store->set_seconds($this->cache_key($name), false, 315360000);
    }

    /**
     * Turns the flag on for part of the users and saves it: 0.25 = 25%. The same $for always gets
     * the same answer.
     */
    public function ratio(string $name, float $ratio): void
    {
        $ratio = max(0.0, min(1.0, $ratio));
        $this->store->set_seconds($this->cache_key($name), ['ratio' => $ratio], 315360000);
    }

    /** Deletes the saved value: the flag goes back to what define() says. */
    public function forget(string $name): void
    {
        $this->store->forget($this->cache_key($name));
    }

    /** Name of the flag in the cache. */
    public function cache_key(string $name): string
    {
        return 'flag:' . $name;
    }

    /**
     * Number from 0 to 99.99 calculated from the flag and $for, always the same for the same pair.
     * The flag is on when this number is below the ratio.
     */
    public function bucket(string $name, string|int|null $for = null): float
    {
        $material = $name . "\0" . (string) ($for ?? '');
        $hex      = substr(hash('sha256', $material), 0, 8);

        return (hexdec($hex) % 10000) / 100.0;
    }
}
