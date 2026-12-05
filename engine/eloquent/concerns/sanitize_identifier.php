<?php

namespace MUCRM\engine\eloquent\concerns;

use PDO;

/**
 * Trait sanitize_identifier
 *
 * Fornece métodos utilitários para sanitização segura de identificadores SQL
 * (nomes de tabelas, colunas, funções agregadas e aliases) e validação de
 * operadores e conectores booleanos.
 *
 * Previne SQL Injection em cláusulas dinâmicas escapando os identificadores
 * com o delimitador correto para o banco ativo:
 *   - SQL Server:  [coluna], [tabela]
 *   - MySQL:       `coluna`, `tabela`
 *   - PostgreSQL:  "coluna", "tabela"
 *
 * Casos suportados por sanitize_identifier():
 *   - Coluna simples:        'Name'       → [Name]  /  `Name`  /  "Name"
 *   - Qualificado:           'Tab.Col'    → [Tab].[Col]
 *   - Curinga:               '*'          → * (preservado)
 *   - Alias:                 'Col as c'   → [Col] AS [c]
 *   - Função agregada:       'COUNT(id)'  → COUNT([id])
 *
 * @property mixed $db Instância PDO — necessária para detectar o driver ativo.
 */
trait sanitize_identifier
{
    /**
     * Sanitiza um identificador SQL como nome de tabela ou de coluna.
     *
     * Remove caracteres especiais e aplica envelopamento seguro da sintaxe,
     * baseando-se no driver do banco atual (aspas duplas para PostgreSQL,
     * backticks para MySQL, colchetes para SQL Server).
     *
     * @param string $identifier O nome da coluna, tabela ou função agregada.
     * @return string O identificador blindado e envelopado corretamente.
     */
    protected function sanitize_identifier($identifier): string
    {
        if ($identifier === '*' || empty($identifier)) {
            return $identifier;
        }

        // Reset: remove lixo para não duplicar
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

            // Sanitiza o que está dentro dos parênteses recursivamente
            return "{$function}(" . $this->sanitize_identifier($column) . ")";
        }

        // Procuramos " as " de forma insensível (Character.Name as name)
        if (preg_match('/\s+as\s+/i', $identifier)) {
            // Divide em: [0] => "Character.Name", [1] => "name"
            $parts = preg_split('/\s+as\s+/i', $identifier);

            // Sanitiza a origem (pode ter ponto) e o apelido (não deve ter ponto)
            $origin = $this->sanitize_identifier(trim($parts[0]));
            $alias  = $this->sanitize_identifier(trim($parts[1]));

            return "{$origin} AS {$alias}";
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
     * Valida e padroniza um operador SQL contra uma whitelist segura.
     *
     * @param string $operator O operador recebido na chamada do método.
     * @return string O operador sanitizado em formato MAIÚSCULO.
     * @throws \Exception Se o operador não for reconhecido e permitido pelo framework.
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
     * Whitelist de operadores aceitos pelo Query builder.
     *
     * @return string[]
     */
    protected function allowed_operators(): array
    {
        return ['=', '!=', '<>', '>', '<', '>=', '<=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN'];
    }

    /**
     * Valida e sanitiza um conector booleano (AND/OR).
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
