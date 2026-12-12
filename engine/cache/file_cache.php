<?php

namespace MUCRM\engine\cache;

use Closure;

/**
 * Sistema de cache baseado em arquivos para o Framework MUCRM.
 * Permite o armazenamento temporário de dados serializados para reduzir a carga
 * no banco de dados e acelerar o tempo de resposta da aplicação.
 *
 * Namespaces isolam stores em subpastas:
 *   storage/framework/cache/{namespace}/
 */
class file_cache implements store
{
    /** @var string Caminho absoluto para o diretório de armazenamento do cache. */
    protected $path;

    /** Namespace/contexto deste store. */
    protected string $namespace;

    /**
     * Inicializa o diretório de cache garantindo as permissões necessárias.
     *
     * @param string $namespace Contexto isolado (ex: default, admin, api_tokens).
     */
    public function __construct(string $namespace = 'default')
    {
        $this->namespace = $this->sanitize_namespace($namespace);
        // Raiz do projeto consumidor (não a pasta do engine, que pode estar em vendor/).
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
     * Retorna o namespace deste store.
     */
    public function get_namespace(): string
    {
        return $this->namespace;
    }

    /**
     * Sanitiza o nome do namespace para uso seguro em filesystem.
     */
    protected function sanitize_namespace(string $namespace): string
    {
        $namespace = strtolower(trim($namespace));
        $namespace = preg_replace('/[^a-z0-9_\-]/', '_', $namespace) ?: 'default';

        return $namespace === '' ? 'default' : $namespace;
    }

    /**
     * Caminho do arquivo de cache para a chave.
     */
    protected function file_path(string $key): string
    {
        return $this->path . md5($key) . '.cache';
    }

    /**
     * Armazena um valor no cache por um tempo determinado.
     *
     * @param string $key Chave identificadora única.
     * @param mixed $value Dado a ser armazenado (deve ser serializável).
     * @param int $minutes Tempo de vida do cache em minutos.
     */
    public function set(string $key, $value, int $minutes = 1)
    {
        $this->set_seconds($key, $value, max(1, $minutes) * 60);
    }

    /**
     * Armazena um valor no cache com TTL em segundos (mínimo: 1).
     *
     * @param string $key
     * @param mixed  $value
     * @param int    $seconds
     */
    public function set_seconds(string $key, $value, int $seconds = 1): void
    {
        $data = json_encode([
            'expires' => time() + max(1, $seconds),
            'content' => $value,
        ]);

        file_put_contents($this->file_path($key), $data, LOCK_EX);
    }

    /**
     * Alias de set(): armazena um valor com TTL em minutos.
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
     * Recupera um valor do cache. Caso tenha expirado, o arquivo é removido.
     *
     * @param string $key Chave identificadora.
     * @return mixed|null Retorna o conteúdo original ou null se expirado/inexistente.
     */
    public function get($key)
    {
        $file = $this->file_path((string) $key);

        if (!file_exists($file)) {
            return null;
        }

        $raw = file_get_contents($file);

        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);

        if (!is_array($data) || !isset($data['expires'])) {
            @unlink($file);

            return null;
        }

        if (time() > $data['expires']) {
            @unlink($file);

            return null;
        }

        return $data['content'] ?? null;
    }

    /**
     * Incrementa atomicamente um contador em arquivo (com flock).
     * TTL em minutos (mínimo efetivo: 60 segundos).
     *
     * @return int Novo valor do contador.
     */
    public function increment(string $key, int $minutes = 1): int
    {
        return $this->increment_seconds($key, max(1, $minutes) * 60);
    }

    /**
     * Incrementa atomicamente um contador em arquivo (com flock).
     * TTL em segundos (mínimo: 1).
     *
     * @return int Novo valor do contador.
     */
    public function increment_seconds(string $key, int $seconds = 1): int
    {
        $seconds = max(1, $seconds);
        $file    = $this->file_path($key);
        $fp      = fopen($file, 'c+');

        if ($fp === false) {
            $this->set_seconds($key, 1, $seconds);

            return 1;
        }

        try {
            flock($fp, LOCK_EX);

            $raw  = stream_get_contents($fp);
            $data = $raw !== false && $raw !== '' ? json_decode($raw, true) : null;
            $now  = time();

            $current = 0;

            if (is_array($data) && isset($data['expires'], $data['content']) && $now <= $data['expires']) {
                $current = (int) $data['content'];
            }

            $next    = $current + 1;
            $payload = json_encode([
                'expires' => $now + $seconds,
                'content' => $next,
            ]);

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) $payload);
            fflush($fp);

            return $next;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Tenta recuperar um dado do cache; caso não exista, executa a função de retorno (callback),
     * armazena o resultado e o retorna.
     *
     * Ideal para queries pesadas de banco de dados.
     *
     * @param string $key Chave identificadora.
     * @param int $minutes Tempo de expiração.
     * @param Closure $callback Função que gera o dado caso o cache falhe.
     * @return mixed
     */
    public function remember(string $key, int $minutes, Closure $callback)
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        // Executa a lógica que vai no banco
        $value = $callback();

        // Salva o resultado no arquivo
        $this->set($key, $value, $minutes);

        return $value;
    }

    /**
     * Remove um item específico do cache.
     *
     * @param string $key Chave identificadora.
     */
    public function forget($key)
    {
        $file = $this->file_path((string) $key);

        if (file_exists($file)) {
            unlink($file);
        }
    }

    /**
     * @param mixed $value
     */
    public function add_seconds(string $key, $value, int $seconds = 1): bool
    {
        $seconds = max(1, $seconds);
        $file    = $this->file_path($key);

        if ($this->get($key) !== null) {
            return false;
        }

        // Cria o arquivo de forma exclusiva quando possível (dois processos no mesmo segundo).
        $fp = @fopen($file, 'x');

        if ($fp === false) {
            // Já existe: se ainda válido, perde; se expirado, sobrescreve.
            if ($this->get($key) !== null) {
                return false;
            }

            $this->set_seconds($key, $value, $seconds);

            return true;
        }

        try {
            $payload = json_encode([
                'expires' => time() + $seconds,
                'content' => $value,
            ]);
            fwrite($fp, (string) $payload);
            fflush($fp);
        } finally {
            fclose($fp);
        }

        return true;
    }
}
