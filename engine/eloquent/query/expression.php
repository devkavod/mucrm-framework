<?php

namespace MUCRM\engine\eloquent\query;

/**
 * Raw SQL expression, created by DB::raw() or the raw() helper.
 *
 * When used in select(), group_by(), or order_by(), the expression is injected
 * without going through sanitize_identifier(), so functions and free aliases work.
 * Never build the expression from user input.
 *
 * Exemplo:
 *   donation::query()->select(DB::raw('SUM(price) as total'))->first();
 */
final class expression
{
    /**
     * @param string $value Expression SQL.
     */
    public function __construct(private readonly string $value)
    {
    }

    /**
     * Returns the expression SQL, unescaped.
     */
    public function get_value(): string
    {
        return $this->value;
    }

    /**
     * Same as get_value().
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
