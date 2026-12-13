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
        $this->write_locked($key, static fn (): array => [$value, max(1, $seconds)]);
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
     * Recupera um valor do cache (null se não existe ou expirou).
     *
     * Lê com trava compartilhada: nunca vê um arquivo pela metade enquanto outro
     * processo grava. O arquivo vencido não é apagado aqui (veja forget()).
     *
     * @param string $key Chave identificadora.
     * @return mixed|null Retorna o conteúdo original ou null se expirado/inexistente.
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
        $next    = 1;

        $this->write_locked($key, static function (?array $current) use ($seconds, &$next): array {
            $next = (int) ($current['content'] ?? 0) + 1;

            return [$next, $seconds];
        });

        return $next;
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
        if (!is_file($this->file_path((string) $key))) {
            return;
        }

        // Marca como vencido, sob a trava, em vez de apagar: apagar um arquivo que outro
        // processo já abriu (e espera a trava) faria a gravação dele cair num arquivo
        // sem nome, e a trava do add_seconds() seria "ganha" duas vezes.
        $this->write_locked((string) $key, static fn (): ?array => null);
    }

    /**
     * Grava só se a chave não existe (ou venceu): a trava do idempotency, do agendador
     * e das métricas. Ler e gravar acontecem sob a mesma trava do arquivo, então só um
     * processo ganha.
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
     * Lê, decide e grava o arquivo da chave sob trava exclusiva.
     *
     * O arquivo abre sem truncar ('c+') e só é reescrito com a trava: nenhum leitor vê
     * o arquivo vazio. $decide recebe o valor atual (null se não existe ou venceu) e
     * devolve [conteúdo, segundos] ou null para deixar a chave vencida.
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
     * Conteúdo do arquivo como ['expires', 'content'], ou null se vazio, inválido ou vencido.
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
