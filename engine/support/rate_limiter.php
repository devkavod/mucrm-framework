<?php

namespace MUCRM\engine\support;

use MUCRM\engine\cache\file_cache;

/**
 * Class RateLimiter
 *
 * Gerencia a limitação de taxa (rate limiting) de ações no sistema.
 * Ideal para evitar força-bruta em logins, spam em formulários ou excesso de requisições em APIs.
 *
 * @package App\mucrm\engine\support
 */
class rate_limiter
{
    /** @var file_cache */
    protected $cache;

    /**
     * Injeta a dependência do file_cache no construtor.
     */
    public function __construct()
    {
        $this->cache = new file_cache();
    }

    /**
     * Verifica se uma determinada chave (ex: IP, ID do usuário) excedeu o limite máximo de tentativas.
     *
     * @param string $key Identificador único da ação (Ex: 'login_attempts:192.168.0.1').
     * @param int $maxAttempts Quantidade máxima de vezes que a ação pode ser realizada.
     * @return bool Retorna true se o limite foi atingido ou ultrapassado, false caso contrário.
     */
    public function too_many_attempts(string $key, int $maxAttempts): bool
    {
        // Recupera o número de tentativas atuais (retorna null se não existir, que vira 0 com o cast)
        $attempts = (int) $this->cache->get($key);

        return $attempts >= $maxAttempts;
    }

    /**
     * Registra uma nova tentativa para a chave informada e renova o tempo de expiração (castigo).
     * Se a chave já existir, incrementa o número de tentativas e reseta o cronômetro para o tempo definido.
     *
     * @param string $key Identificador único da ação.
     * @param int $decaySeconds Tempo de expiração em SEGUNDOS (mínimo: 1). Após esse tempo sem novas tentativas, o contador zera.
     * @return int O número atualizado de tentativas registradas.
     */
    public function hit(string $key, int $decaySeconds = 1): int
    {
        $timerKey     = $key . ':timer';
        $decaySeconds = max(1, $decaySeconds);

        // Incremento atômico sob lock de arquivo
        $attempts = $this->cache->increment_seconds($key, $decaySeconds);

        $this->cache->set_seconds($timerKey, time() + $decaySeconds, $decaySeconds);

        return $attempts;
    }

    /**
     * Limpa completamente os registros de tentativas e de tempo (timer) de uma chave.
     * Deve ser chamado sempre que uma ação for bem-sucedida (ex: login efetuado com sucesso).
     *
     * @param string $key Identificador único da ação.
     * @return void
     */
    public function clear(string $key): void
    {
        $this->cache->forget($key);
        $this->cache->forget($key . ':timer');
    }

    /**
     * Calcula quantos segundos restam para que a punição/castigo de uma chave expire.
     *
     * @param string $key Identificador único da ação.
     * @return int Quantidade de segundos restantes (retorna 0 se já tiver expirado).
     */
    public function available_in(string $key): int
    {
        $expiresAt = (int) $this->cache->get($key . ':timer');

        if ($expiresAt <= time()) {
            return 0;
        }

        return $expiresAt - time();
    }
}
