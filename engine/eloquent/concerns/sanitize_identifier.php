<?php

namespace MUCRM\engine\eloquent\concerns;

use PDO;

/**
 * Trait sanitize_identifier
 *
 * Helpers that safely sanitize SQL identifiers (table names, columns,
 * aggregate functions, and aliases) and validate operators and boolean
 * connectors.
 *
 * Prevents SQL injection in dynamic clauses by wrapping identifiers with
 * the delimiter of the active database:
 *   - SQL Server:  [coluna], [tabela]
 *   - MySQL:       `coluna`, `tabela`
 *   - PostgreSQL:  "coluna", "tabela"
 *
 * Cases sanitize_identifier() handles:
 *   - Plain column:          'Name'       → [Name]  /  `Name`  /  "Name"
 *   - Qualified:             'Tab.Col'    → [Tab].[Col]
 *   - Wildcard:              '*'          → * (kept as is)
 *   - Alias:                 'Col as c'   → [Col] AS [c]
 *   - Aggregate:             'COUNT(id)'  → COUNT([id])
 *   - Collation:             'Tab.Col COLLATE DATABASE_DEFAULT' → [Tab].[Col] COLLATE DATABASE_DEFAULT
 *
 * For free SQL (functions, CASE, CAST...) use the *_raw() variants or raw().
 *
 * @property mixed $db PDO instance — needed to detect the active driver.
 */
trait sanitize_identifier
{
    /**
     * Sanitizes a SQL identifier such as a table or column name.
     *
     * Strips special characters and wraps the name for the current driver
     * (double quotes for PostgreSQL, backticks for MySQL, brackets for SQL Server).
     *
     * @param string $identifier Column, table, or aggregate function name.
     * @return string The identifier, wrapped for the driver.
     */
    protected function sanitize_identifier($identifier): string
    {
        if ($identifier === '*' || empty($identifier)) {
            return $identifier;
        }

        // Reset: strip leftover quotes so they are not doubled
        $identifier = str_replace(['[', ']', '`', '"'], '', $identifier);

        $driver = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME);

        [$open, $close] = match (true) {
            in_array($driver, ['sqlsrv', 'dblib'], true) => ['[', ']'],
            $driver === 'pgsql'                          => ['"', '"'],
            default                                      => ['`', '`'],
        };

        if (preg_match('/^([a-zA-Z_]+)\((.*)\)$/', trim($identifier), $matches)) {
            $function = strtoupper($matches[1]); // SUM, COUNT...
            $column   = trim($matches[2]);

            // Sanitize whatever is inside the parentheses, recursively
            return "{$function}(" . $this->sanitize_identifier($column) . ")";
        }

        // Look for " as " case-insensitively (employees.name as employee_name)
        if (preg_match('/\s+as\s+/i', $identifier)) {
            // Split into: [0] => "employees.name", [1] => "employee_name"
            $parts = preg_split('/\s+as\s+/i', $identifier);

            // Sanitize the source (it may contain a dot) and the alias (it should not)
            $origin = $this->sanitize_identifier(trim($parts[0]));
            $alias  = $this->sanitize_identifier(trim($parts[1]));

            return "{$origin} AS {$alias}";
        }

        // Column with COLLATE (employees.name COLLATE DATABASE_DEFAULT): the column
        // is escaped and the collation follows, outside the delimiters.
        if (preg_match('/^(.+?)\s+COLLATE\s+(\S+)$/i', trim($identifier), $matches)) {
            return $this->sanitize_identifier(trim($matches[1])) . ' COLLATE ' . $this->sanitize_collation($matches[2], $driver);
        }

        if (str_contains($identifier, '.')) {
            $parts = explode('.', $identifier);

            $sanitized = array_map(function ($part) use ($open, $close) {
                $part = trim($part);

                if ($part === '*') {
                    return '*';
                }

                $p = preg_replace('/[^a-zA-Z0-9_]/', '', $part);

                return "{$open}{$p}{$close}";
            }, $parts);

            return implode('.', $sanitized);
        }

        $clean = preg_replace('/[^a-zA-Z0-9_]/', '', $identifier);

        return "{$open}{$clean}{$close}";
    }

    /**
     * Validates the collation name used in "column COLLATE name".
     *
     * MySQL and SQL Server get the bare name (utf8mb4_bin, Latin1_General_CS_AS,
     * DATABASE_DEFAULT). On PostgreSQL the collation is an identifier and is
     * quoted ("C", "pt_BR.utf8").
     *
     * @throws \InvalidArgumentException If the name contains characters that are not allowed.
     */
    protected function sanitize_collation(string $collation, string $driver): string
    {
        if ($driver === 'pgsql') {
            if (preg_match('/^[A-Za-z0-9_.\-]+$/', $collation) !== 1) {
                throw new \InvalidArgumentException("Collation inválida: {$collation}");
            }

            return '"' . $collation . '"';
        }

        if (preg_match('/^[A-Za-z0-9_]+$/', $collation) !== 1) {
            throw new \InvalidArgumentException("Collation inválida: {$collation}");
        }

        return $collation;
    }

    /**
     * Validates a SQL operator against the allowed list.
     *
     * @param string $operator Operator passed to the method.
     * @return string The operator, uppercased.
     * @throws \Exception If the operator is not recognized.
     */
    protected function sanitize_operator($operator): string
    {
        $normalized = is_string($operator) ? strtoupper(preg_replace('/\s+/', ' ', trim($operator))) : '';

        if (!in_array($normalized, $this->allowed_operators(), true)) {
            throw new \InvalidArgumentException('Operador inválido: ' . (is_scalar($operator) ? (string) $operator : gettype($operator)));
        }

        return $normalized;
    }

    /**
     * Operators the query builder accepts.
     *
     * @return string[]
     */
    protected function allowed_operators(): array
    {
        return ['=', '!=', '<>', '>', '<', '>=', '<=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN'];
    }

    /**
     * Validates a boolean connector (AND/OR).
     * @param string $boolean
     * @return string
     */
    protected function sanitize_boolean($boolean): string
    {
        return in_array(strtoupper($boolean), ['AND', 'OR'])
            ? strtoupper($boolean)
            : 'AND';
    }
}
