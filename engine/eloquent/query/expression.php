<?php

namespace MUCRM\engine\eloquent\query;

/**
 * A piece of SQL that goes into the query as it is. Created by DB::raw() or raw().
 *
 * Used in select(), group_by(), or order_by(), it does not go through
 * sanitize_identifier() (the check of names), so functions and any AS name work.
 * Never build the expression from user input.
 *
 * Example:
 *   donation::query()->select(DB::raw('SUM(price) as total'))->first();
 */
final class expression
{
    /**
     * @param string $value The SQL.
     */
    public function __construct(private readonly string $value)
    {
    }

    /**
     * Returns the SQL as it was written.
     */
    public function get_value(): string
    {
        return $this->value;
    }

    /**
     * The same as get_value().
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
