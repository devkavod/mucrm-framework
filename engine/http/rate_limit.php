<?php

namespace MUCRM\engine\http;

use Closure;

/**
 * Um limite de requisições: quantas por janela, e de quem é a conta.
 *
 *   rate_limit::per_minute(60);              // 60 por minuto, por usuário logado (ou IP)
 *   rate_limit::per_minute(5)->by_ip();      // login: sempre por IP
 *   rate_limit::per_hour(20)->by_user();     // só conta usuário logado; anônimo, por IP
 *   rate_limit::per_day(1000)->by(fn () => request()->header('X-Partner-Id'));
 *   rate_limit::none();                       // sem limite
 *
 * A janela é fixa: 60 por minuto são 60 do minuto 10:41 e mais 60 do 10:42.
 */
final class rate_limit
{
    /**
     * @param int          $max          Requisições por janela (0 com $unlimited).
     * @param int          $decaySeconds Tamanho da janela, em segundos.
     * @param string       $by           'auto' (usuário, senão IP), 'ip', 'user' ou 'custom'.
     * @param Closure|null $key          Com 'custom': devolve a chave da conta.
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

    public static function per_second(int $max, int $seconds = 1): self
    {
        return new self(max(1, $max), max(1, $seconds));
    }

    public static function per_minute(int $max, int $minutes = 1): self
    {
        return new self(max(1, $max), max(1, $minutes) * 60);
    }

    public static function per_hour(int $max, int $hours = 1): self
    {
        return new self(max(1, $max), max(1, $hours) * 3600);
    }

    public static function per_day(int $max, int $days = 1): self
    {
        return new self(max(1, $max), max(1, $days) * 86400);
    }

    /** Sem limite (útil num limitador com nome que libera alguns usuários). */
    public static function none(): self
    {
        return new self(0, 1, 'auto', null, true);
    }

    /** Conta sempre por IP (o real, com os proxies confiáveis). */
    public function by_ip(): self
    {
        return new self($this->max, $this->decaySeconds, 'ip', null, $this->unlimited);
    }

    /** Conta por usuário logado; sem login, por IP. É o padrão. */
    public function by_user(): self
    {
        return new self($this->max, $this->decaySeconds, 'user', null, $this->unlimited);
    }

    /**
     * Chave própria: a função devolve o identificador (id do parceiro, da empresa...).
     * Vazia ou null cai no IP.
     */
    public function by(Closure $key): self
    {
        return new self($this->max, $this->decaySeconds, 'custom', $key, $this->unlimited);
    }
}
