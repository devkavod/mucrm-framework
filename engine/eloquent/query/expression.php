<?php

namespace MUCRM\engine\eloquent\query;

/**
 * Expressão SQL bruta (equivalente ao DB::raw() do Laravel).
 *
 * Quando usada em select()/group_by()/order_by(), a expressão é injetada
 * sem passar por sanitizeIdentifier(), permitindo funções e aliases livres.
 *
 * Exemplo:
 *   donation::query()->select(DB::raw('SUM(price) as total'))->first();
 */
final class expression
{
    public function __construct(private readonly string $value)
    {
    }

    public function get_value(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
