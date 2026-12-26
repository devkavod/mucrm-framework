<?php

namespace MUCRM\engine\eloquent\concerns;

use PDO;

/**
 * Trait sanitize_identifier
 *
 * Makes the names that go into the SQL safe (tables, columns, functions and the
 * names given with AS), and checks the operators (=, >, LIKE...) and the words
 * AND and OR.
 *
 * This stops someone from hiding SQL commands inside a name (SQL injection). Each database
 * has its own quotes for names:
 *   - SQL Server:  [coluna], [tabela]
 *   - MySQL:       `coluna`, `tabela`
 *   - PostgreSQL:  "coluna", "tabela"
 *
 * What sanitize_identifier() accepts:
 *   - Plain column:          'Name'       → [Name]  /  `Name`  /  "Name"
 *   - With the table:        'Tab.Col'    → [Tab].[Col]
 *   - All the columns:       '*'          → * (stays as it is)
 *   - With a new name:       'Col as c'   → [Col] AS [c]
 *   - With a function:       'COUNT(id)'  → COUNT([id])
 *   - With COLLATE:          'Tab.Col COLLATE DATABASE_DEFAULT' → [Tab].[Col] COLLATE DATABASE_DEFAULT
 *
 * For other SQL (functions, CASE, CAST...) use the *_raw() methods or raw().
 *
 * @property mixed $db Database connection, used to know the current driver.
 */
trait sanitize_identifier
{
    /**
     * Functions accepted around a column name. The name may come from the URL
     * (?sort=...), so for any other function (SLEEP, LOAD_FILE...) the code must use raw().
     *
     * @var list<string>
     */
    private static array $columnFunctions = [
        'COUNT', 'COUNT_BIG', 'SUM', 'AVG', 'MIN', 'MAX', 'STDEV', 'STDDEV', 'VAR', 'VARIANCE',
        'LOWER', 'UPPER', 'TRIM', 'LTRIM', 'RTRIM', 'REVERSE', 'LENGTH', 'CHAR_LENGTH', 'CHARACTER_LENGTH',
        'LEN', 'DATALENGTH', 'HEX', 'ASCII', 'CONCAT', 'COALESCE', 'ISNULL',
        'ABS', 'CEIL', 'CEILING', 'FLOOR', 'ROUND', 'SIGN', 'SQRT',
        'DATE', 'TIME', 'YEAR', 'QUARTER', 'MONTH', 'WEEK', 'DAY', 'DAYOFMONTH', 'DAYOFWEEK', 'DAYOFYEAR',
        'WEEKDAY', 'HOUR', 'MINUTE', 'SECOND', 'LAST_DAY', 'EOMONTH', 'UNIX_TIMESTAMP',
        'STRING_AGG', 'GROUP_CONCAT', 'ANY_VALUE', 'BOOL_AND', 'BOOL_OR', 'DISTINCT',
    ];

    /**
     * Makes a table or column name safe to go into the SQL.
     *
     * Removes special characters and puts the name in the quotes of the current database
     * (double quotes on PostgreSQL, backticks on MySQL, brackets on SQL Server).
     *
     * @param string $identifier Column, table, or function with a column.
     * @return string The name in quotes.
     */
    protected function sanitize_identifier($identifier): string
    {
        if ($identifier === '*' || empty($identifier)) {
            return $identifier;
        }

        // Without this check, 'meta->city' would become the column "metacity" without any warning.
        if (str_contains($identifier, '->')) {
            throw new \InvalidArgumentException("Caminho JSON [{$identifier}] só é aceito em where() e or_where(): nos outros métodos use a versão *_raw().");
        }

        // Remove the quotes that came with the name, so they are not doubled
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

            if (!in_array($function, self::$columnFunctions, true)) {
                throw new \InvalidArgumentException("Função SQL [{$function}] não é aceita como nome de coluna: use raw() ou a versão *_raw() do método.");
            }

            // Call this same method for the column inside the parentheses
            return "{$function}(" . $this->sanitize_identifier($column) . ")";
        }

        // Look for " as ", in upper or lower case (employees.name as employee_name)
        if (preg_match('/\s+as\s+/i', $identifier)) {
            // Split into: [0] => "employees.name", [1] => "employee_name"
            $parts = preg_split('/\s+as\s+/i', $identifier);

            // Make both parts safe: the column (it may have a dot) and the new name (it may not)
            $origin = $this->sanitize_identifier(trim($parts[0]));
            $alias  = $this->sanitize_identifier(trim($parts[1]));

            return "{$origin} AS {$alias}";
        }

        // Column with COLLATE (employees.name COLLATE DATABASE_DEFAULT): only the column
        // goes in quotes.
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
     * Checks the collation name (the comparison rules of a text) used in "column COLLATE name".
     *
     * On MySQL and SQL Server the name goes without quotes (utf8mb4_bin, Latin1_General_CS_AS,
     * DATABASE_DEFAULT). On PostgreSQL it goes in quotes
     * ("C", "pt_BR.utf8").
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
     * Accepts only the operators of the list.
     *
     * @param string $operator
     * @return string The operator in upper case.
     * @throws \Exception If the operator is not in the list.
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
     * Accepts only AND or OR.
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
