<?php

namespace MUCRM\engine\eloquent\query;

/**
 * Expressão SQL bruta, criada por DB::raw() ou pelo helper raw().
 *
 * Quando usada em select()/group_by()/order_by(), a expressão é injetada
 * sem passar por sanitize_identifier(), permitindo funções e aliases livres.
 * Nunca monte a expressão com dados vindos do usuário.
 *
 * Exemplo:
 *   donation::query()->select(DB::raw('SUM(price) as total'))->first();
 */
final class expression
{
    /**
     * @param string $value SQL da expressão.
     */
    public function __construct(private readonly string $value)
    {
    }

    /**
     * Retorna o SQL da expressão, sem escape.
     */
    public function get_value(): string
    {
        return $this->value;
    }

    /**
     * Mesmo que get_value().
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
