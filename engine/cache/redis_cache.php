<?php

namespace MUCRM\engine\cache;

use Closure;
use MUCRM\engine\support\redis_connection;

/**
 * Store de cache em Redis (ext-redis). Prefixo por namespace.
 * Valores usam o mesmo envelope JSON do file_cache (expires + content).
 */
final class redis_cache implements store
{
    protected string $namespace;

    protected string $connection;

    public function __construct(string $namespace = 'default', string $connection = 'default')
    {
        $this->namespace  = $this->sanitize_namespace($namespace);
        $this->connection = $connection !== '' ? $connection : 'default';
    }

    public function get_namespace(): string
    {
        return $this->namespace;
    }

    protected function sanitize_namespace(string $namespace): string
    {
        $namespace = strtolower(trim($namespace));
        $namespace = preg_replace('/[^a-z0-9_\-]/', '_', $namespace) ?: 'default';

        return $namespace === '' ? 'default' : $namespace;
    }

    protected function redis_key(string $key): string
    {
        return 'mucrm:cache:' . $this->namespace . ':' . $key;
    }

    protected function redis(): \Redis
    {
        return redis_connection::client($this->connection);
    }

    /** @param mixed $value */
    public function set(string $key, $value, int $minutes = 1)
    {
        $this->set_seconds($key, $value, max(1, $minutes) * 60);
    }

    /** @param mixed $value */
    public function set_seconds(string $key, $value, int $seconds = 1): void
    {
        $seconds = max(1, $seconds);
        $payload = json_encode([
            'expires' => time() + $seconds,
            'content' => $value,
        ]);

        $this->redis()->setex($this->redis_key($key), $seconds, (string) $payload);
    }

    /** @param mixed $value */
    public function put(string $key, $value, int $minutes = 1): void
    {
        $this->set($key, $value, $minutes);
    }

    public function get($key)
    {
        $raw = $this->redis()->get($this->redis_key((string) $key));

        if ($raw === false || $raw === null || $raw === '') {
            return null;
        }

        $data = json_decode((string) $raw, true);

        // Vencido ou inválido: só responde null. Não apaga: o TTL do Redis já cuida
        // disso, e apagar aqui poderia levar junto um valor que outro processo acabou
        // de gravar na mesma chave.
        if (!is_array($data) || !isset($data['expires']) || time() > (int) $data['expires']) {
            return null;
        }

        return $data['content'] ?? null;
    }

    public function increment(string $key, int $minutes = 1): int
    {
        return $this->increment_seconds($key, max(1, $minutes) * 60);
    }

    /**
     * Soma 1 no contador, numa operação só dentro do Redis (script Lua): dois processos
     * ao mesmo tempo nunca leem o mesmo valor. É o contador do rate_limiter (login,
     * throttle). Mesmo formato do set_seconds() e mesma regra do cache em arquivo: cada
     * incremento renova a validade.
     */
    public function increment_seconds(string $key, int $seconds = 1): int
    {
        $seconds = max(1, $seconds);

        $script = <<<'LUA'
            local now, ttl = tonumber(ARGV[1]), tonumber(ARGV[2])
            local next = 1
            local raw = redis.call('GET', KEYS[1])
            if raw then
                local ok, data = pcall(cjson.decode, raw)
                if ok and type(data) == 'table' and tonumber(data.expires) and tonumber(data.content)
                    and now <= tonumber(data.expires) then
                    next = tonumber(data.content) + 1
                end
            end
            redis.call('SETEX', KEYS[1], ttl, cjson.encode({expires = now + ttl, content = next}))
            return next
            LUA;

        return (int) $this->redis()->eval($script, [$this->redis_key($key), time(), $seconds], 1);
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
        $this->redis()->del($this->redis_key((string) $key));
    }

    /**
     * @param mixed $value
     */
    public function add_seconds(string $key, $value, int $seconds = 1): bool
    {
        $seconds = max(1, $seconds);
        $payload = json_encode([
            'expires' => time() + $seconds,
            'content' => $value,
        ]);

        // SET key value EX seconds NX. No phpredis o NX vai como valor da lista:
        // ['nx' => true] é ignorado, a chave seria sobrescrita e todos "ganhariam".
        return (bool) $this->redis()->set(
            $this->redis_key($key),
            (string) $payload,
            ['nx', 'ex' => $seconds]
        );
    }
}
