<?php

namespace MUCRM\engine\cache;

use Closure;

/**
 * File cache for the MUCRM framework.
 * Holds serialized data for a while so the database does less work
 * and responses come back faster.
 *
 * Namespaces isolate stores in subfolders:
 *   storage/framework/cache/{namespace}/
 */
class file_cache implements store
{
    /** @var string Absolute path to the cache directory. */
    protected $path;

    /** Namespace / context of this store. */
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

        if (!is_dir($this->path)) {
            mkdir($this->path, 0775, true);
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
     * Makes the namespace name safe for the filesystem.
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
     * Stores a value in the cache for a given time.
     *
     * @param string $key Unique key.
     * @param mixed $value Value to store (must be serializable).
     * @param int $minutes How long the cache lives, in minutes.
     */
    public function set(string $key, $value, int $minutes = 1)
    {
        $this->set_seconds($key, $value, max(1, $minutes) * 60);
    }

    /**
     * Stores a value with a TTL in seconds (minimum: 1).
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
     * Alias of set(): stores a value with a TTL in minutes.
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
     * Reads under a shared lock: never sees a half-written file while another
     * process is writing. An expired file is not deleted here (see forget()).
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
     * Atomically increments a file counter (with flock).
     * TTL in minutes (effective minimum: 60 seconds).
     *
     * @return int The counter's new value.
     */
    public function increment(string $key, int $minutes = 1): int
    {
        return $this->increment_seconds($key, max(1, $minutes) * 60);
    }

    /**
     * Atomically increments a file counter (with flock).
     * TTL in seconds (minimum: 1).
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
     * Tries the cache; if the value is missing, runs the callback,
     * stores the result and returns it.
     *
     * Handy for heavy database queries.
     *
     * @param string $key Cache key.
     * @param int $minutes How long until it expires.
     * @param Closure $callback Builds the value when the cache misses.
     * @return mixed
     */
    public function remember(string $key, int $minutes, Closure $callback)
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        // Run the work that hits the database
        $value = $callback();

        // Store the result in the file
        $this->set($key, $value, $minutes);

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

        // Mark it expired under the lock instead of deleting: deleting a file another
        // process already opened (and is waiting to lock) would make that write land
        // on an unnamed file, and the add_seconds() lock could be "won" twice.
        $this->write_locked((string) $key, static fn (): ?array => null);
    }

    /**
     * Writes only if the key is missing (or expired): the lock for idempotency, the
     * scheduler and metrics. Read and write happen under the same file lock, so only
     * one process wins.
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
     * Reads, decides and writes the key's file under an exclusive lock.
     *
     * The file opens without truncating ('c+') and is rewritten only while locked:
     * no reader sees an empty file. $decide gets the current value (null if missing
     * or expired) and returns [content, seconds], or null to leave the key expired.
     *
     * @param callable(array{expires: int, content: mixed}|null): (array{0: mixed, 1: int}|null) $decide
     */
    private function write_locked(string $key, callable $decide): void
    {
        $fp = fopen($this->file_path($key), 'c+');

        if ($fp === false) {
            throw new \RuntimeException('Cache: não foi possível abrir o arquivo da chave ' . $key . ' em ' . $this->path);
        }

        try {
            flock($fp, LOCK_EX);

            $next    = $decide(self::decode(stream_get_contents($fp)));
            $payload = json_encode($next === null
                ? ['expires' => 0, 'content' => null]
                : ['expires' => time() + $next[1], 'content' => $next[0]]);

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) $payload);
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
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
