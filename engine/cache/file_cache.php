<?php

namespace MUCRM\engine\cache;

use Closure;
use MUCRM\engine\support\log;

/**
 * Cache stored in files: keeps a value for a while so the application
 * does not repeat a slow query.
 *
 * Each namespace has its own folder, so equal keys do not mix:
 *   storage/framework/cache/{namespace}/
 */
class file_cache implements store, releases_locks
{
    /** @var string Absolute path to the cache directory. */
    protected $path;

    /** Name that separates this store's keys from the others. */
    protected string $namespace;

    /**
     * Sets up the cache directory and the permissions it needs.
     *
     * @param string $namespace Isolated context (e.g. default, admin, api_tokens).
     */
    public function __construct(string $namespace = 'default')
    {
        $this->namespace = $this->sanitize_namespace($namespace);
        // Root of the consuming project (not the engine folder, which may live in vendor/).
        $root            = \MUCRM\engine\core\kernel::base_path();
        $base            = $root !== ''
            ? $root . '/storage/framework/cache/'
            : __DIR__ . '/../../../storage/framework/cache/';

        $this->path = $this->namespace === 'default'
            ? $base
            : $base . $this->namespace . '/';

        // Another process may create it at the same moment; without permission, the write says so.
        if (!is_dir($this->path)) {
            @mkdir($this->path, 0775, true);
        }
    }

    /**
     * This store's namespace.
     */
    public function get_namespace(): string
    {
        return $this->namespace;
    }

    /**
     * Turns the namespace into a safe folder name.
     */
    protected function sanitize_namespace(string $namespace): string
    {
        $namespace = strtolower(trim($namespace));
        $namespace = preg_replace('/[^a-z0-9_\-]/', '_', $namespace) ?: 'default';

        return $namespace === '' ? 'default' : $namespace;
    }

    /**
     * Cache file path for this key.
     */
    protected function file_path(string $key): string
    {
        return $this->path . md5($key) . '.cache';
    }

    /**
     * Stores a value in the cache for a given time. An array comes back as an array, a float
     * as a float, and an object as an array (the file is JSON).
     *
     * @param string $key Unique key.
     * @param mixed $value Value to store (it must be possible to turn it into JSON).
     * @param int $minutes How long the cache lives, in minutes.
     */
    public function set(string $key, $value, int $minutes = 1)
    {
        $this->set_seconds($key, $value, max(1, $minutes) * 60);
    }

    /**
     * Stores a value for a number of seconds (minimum: 1).
     *
     * @param string $key
     * @param mixed  $value
     * @param int    $seconds
     */
    public function set_seconds(string $key, $value, int $seconds = 1): void
    {
        $this->write_locked($key, static fn (): array => [$value, max(1, $seconds)]);
    }

    /**
     * The same as set(): stores a value for a number of minutes.
     *
     * @param string $key
     * @param mixed  $value
     * @param int    $minutes
     */
    public function put(string $key, $value, int $minutes = 1): void
    {
        $this->set($key, $value, $minutes);
    }

    /**
     * Reads a value from the cache (null if it is missing or expired).
     *
     * Waits for whoever is writing the file, so it never reads half of a value.
     * An expired file is not deleted here (see forget()).
     *
     * @param string $key Cache key.
     * @return mixed|null The original content, or null if expired or missing.
     */
    public function get($key)
    {
        $fp = @fopen($this->file_path((string) $key), 'r');

        if ($fp === false) {
            return null;
        }

        try {
            flock($fp, LOCK_SH);
            $data = self::decode(stream_get_contents($fp));
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }

        return $data === null ? null : ($data['content'] ?? null);
    }

    /**
     * Adds 1 to a counter. The file is locked, so two processes at the same moment
     * both count. Kept for $minutes (minimum: 1 minute), starting again at each call.
     *
     * @return int The counter's new value.
     */
    public function increment(string $key, int $minutes = 1): int
    {
        return $this->increment_seconds($key, max(1, $minutes) * 60);
    }

    /**
     * Adds 1 to a counter. The file is locked, so two processes at the same moment
     * both count. Kept for $seconds (minimum: 1), starting again at each call.
     *
     * @return int The counter's new value.
     */
    public function increment_seconds(string $key, int $seconds = 1): int
    {
        $seconds = max(1, $seconds);
        $next    = 1;

        $this->write_locked($key, static function (?array $current) use ($seconds, &$next): array {
            $next = (int) ($current['content'] ?? 0) + 1;

            return [$next, $seconds];
        });

        return $next;
    }

    /**
     * Returns the stored value. When there is none, runs the callback,
     * stores the result and returns it.
     *
     * Useful for slow database queries.
     *
     * @param string $key Cache key.
     * @param int $minutes How long until it expires.
     * @param Closure $callback Builds the value when it is not in the cache.
     * @return mixed
     */
    public function remember(string $key, int $minutes, Closure $callback)
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        // Not in the cache: build the value.
        $value = $callback();

        // If two requests get here at the same time, both run the callback and the last value stays.
        try {
            $this->set($key, $value, $minutes);
        } catch (\InvalidArgumentException $e) {
            // The value could not be stored, but it is still the right answer.
            log::error($e->getMessage());
        }

        return $value;
    }

    /**
     * Removes one item from the cache.
     *
     * @param string $key Cache key.
     */
    public function forget($key)
    {
        if (!is_file($this->file_path((string) $key))) {
            return;
        }

        // Writes the file as expired instead of deleting it. Another process may already have
        // this file open, waiting to write: with the file deleted, its value would be lost, and
        // two processes could both get the same add_seconds() lock.
        $this->write_locked((string) $key, static fn (): ?array => null);
    }

    /** Removes the key only if its value is $value. Returns false when nothing was removed. */
    public function forget_if(string $key, $value): bool
    {
        if (!is_file($this->file_path($key))) {
            return false;
        }

        $removed = false;

        $this->write_locked($key, static function (?array $current) use ($value, &$removed): ?array {
            $removed = $current !== null && $current['content'] === $value;

            return $current === null || $removed
                ? null
                : [$current['content'], max(1, $current['expires'] - time())];
        });

        return $removed;
    }

    /**
     * Stores the value only if the key is missing or expired. Returns true for whoever stored it.
     * It works as a lock: reading and writing happen with the file locked, so between
     * processes that try at the same moment only one gets true.
     *
     * @param mixed $value
     */
    public function add_seconds(string $key, $value, int $seconds = 1): bool
    {
        $added = false;

        $this->write_locked($key, static function (?array $current) use ($value, $seconds, &$added): ?array {
            if ($current !== null) {
                return [$current['content'] ?? null, max(1, (int) $current['expires'] - time())];
            }

            $added = true;

            return [$value, max(1, $seconds)];
        });

        return $added;
    }

    /**
     * Reads the value, changes it and writes it, with no other process in between.
     *
     *   $cache->update('totals', fn (?array $totals) => ['orders' => ($totals['orders'] ?? 0) + 1], 60);
     *
     * @param callable(mixed): mixed $change Gets the current value (null if missing or expired).
     */
    public function update(string $key, callable $change, int $minutes = 1): void
    {
        $this->write_locked($key, static fn (?array $current): array => [
            $change($current['content'] ?? null),
            max(1, $minutes) * 60,
        ]);
    }

    /**
     * Deletes a cache file that expired. Used by cache:prune.
     *
     * @internal
     * @param int $grace Seconds past the expiry before the file goes.
     */
    public static function delete_expired_file(string $path, int $grace = 60): bool
    {
        $fp = @fopen($path, 'r');

        if ($fp === false) {
            return false;
        }

        try {
            // Another process is using the file: leave it for the next time.
            if (!flock($fp, LOCK_EX | LOCK_NB)) {
                return false;
            }

            // Another cache:prune may have deleted this file, and someone may already have created
            // a new one with the same name. Deleting now would delete the new one.
            if (!self::is_same_file($fp, $path)) {
                return false;
            }

            $data    = json_decode((string) stream_get_contents($fp), true);

            if (is_array($data) && isset($data['expires'])) {
                $expires = (int) $data['expires'];
            } else {
                // A broken file has no expiry: with no grace it goes now, otherwise its age counts.
                $expires = $grace === 0 ? 0 : (int) filemtime($path);
            }

            // The file is still locked here. A process waiting to write sees that the file
            // is gone and creates another (see open_locked()).
            return time() > $expires + $grace && @unlink($path);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Does the file hold a value that has not expired? Used by cache:clear.
     *
     * @internal
     */
    public static function is_live_file(string $path): bool
    {
        return self::decode(@file_get_contents($path)) !== null;
    }

    /**
     * Reads the key's file, decides what to store and writes it, with the file locked for others.
     *
     * Opening with 'c+' keeps the old content until the new one is written, so nobody
     * reads an empty file. $decide gets the current value (null if missing or expired)
     * and returns [content, seconds], or null to leave the key expired.
     *
     * @param callable(array{expires: int, content: mixed}|null): (array{0: mixed, 1: int}|null) $decide
     */
    private function write_locked(string $key, callable $decide): void
    {
        $fp = $this->open_locked($key);

        try {
            $next = $decide(self::decode(stream_get_contents($fp)));

            // Done before touching the file: if the value cannot be stored, the old one stays.
            $payload = $next === null
                ? envelope::encode($key, null, 0)
                : envelope::encode($key, $next[0], time() + $next[1]);

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, $payload);
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Opens the key's file and locks it, waiting for its turn.
     *
     * cache:prune and cache:clear may delete the file while this process waits for the lock.
     * Writing to a deleted file would lose the value, so it checks that the open file is
     * still the one in the folder, and opens it again when it is not.
     *
     * @return resource
     */
    private function open_locked(string $key)
    {
        $path = $this->file_path($key);

        for ($try = 0; $try < 50; $try++) {
            if (!is_dir($this->path)) {
                @mkdir($this->path, 0775, true);
            }

            $fp = @fopen($path, 'c+');

            if ($fp !== false) {
                flock($fp, LOCK_EX);

                if (self::is_same_file($fp, $path)) {
                    return $fp;
                }

                flock($fp, LOCK_UN);
                fclose($fp);
            }

            usleep(1000);
        }

        throw new \RuntimeException('Cache: não foi possível abrir o arquivo da chave ' . $key . ' em ' . $this->path);
    }

    /**
     * Is the open file still the one in the folder? False when it was deleted, or deleted and
     * created again, after it was opened.
     *
     * @param resource $fp
     */
    private static function is_same_file($fp, string $path): bool
    {
        clearstatcache(true, $path);

        $inFolder = @stat($path);
        $opened   = fstat($fp);

        return $inFolder !== false && $opened !== false && $inFolder['ino'] === $opened['ino'];
    }

    /**
     * File contents as ['expires', 'content'], or null if empty, invalid or expired.
     *
     * @return array{expires: int, content: mixed}|null
     */
    private static function decode(string|false $raw): ?array
    {
        if ($raw === false || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);

        if (!is_array($data) || !isset($data['expires']) || time() > (int) $data['expires']) {
            return null;
        }

        return ['expires' => (int) $data['expires'], 'content' => $data['content'] ?? null];
    }
}
