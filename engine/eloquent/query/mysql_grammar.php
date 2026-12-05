<?php

namespace MUCRM\engine\eloquent\query;

/**
 * Gramática MySQL
 *
 * Implementa a compilação de queries SQL compatível com MySQL 5.7+.
 *
 * Diferenças em relação à gramática genérica:
 *
 * 1) Identificadores escapados com backticks: `coluna`, `tabela`
 *
 * 2) Paginação via LIMIT/OFFSET nativo:
 *    SELECT `col` FROM `tabela` LIMIT 10 OFFSET 20
 *
 * 3) Lock pessimista via FOR UPDATE ao final do SELECT:
 *    SELECT `col` FROM `tabela` WHERE ... LIMIT 1 FOR UPDATE
 *    Deve ser utilizado dentro de uma transação (DB::transaction).
 *
 * 4) Busca de jobs na fila via FOR UPDATE SKIP LOCKED (MySQL 8+).
 */
class mysql_grammar extends grammar
{
    /**
     * Envolve o identificador com crases: `coluna`.
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '`' . str_replace('`', '``', $value) . '`';
    }

    /**
     * Monta o SELECT com as colunas já sanitizadas pelo sanitize_identifier().
     * NÃO chamar wrap() novamente — as colunas já carregam backticks ao chegar aqui.
     * MySQL não precisa de TOP N — paginação é feita via LIMIT/OFFSET.
     */
    protected function compile_columns(\MUCRM\engine\eloquent\builder $query): string
    {
        return "SELECT " . implode(', ', $query->get_columns());
    }

    protected function compile_limit_offset(\MUCRM\engine\eloquent\builder $query): string
    {
        if ($query->get_limit() > 0) {
            $sql = " LIMIT {$query->get_limit()}";

            if ($query->get_offset() > 0) {
                $sql .= " OFFSET {$query->get_offset()}";
            }

            return $sql;
        }

        return '';
    }

    /**
     * Usa FOR UPDATE SKIP LOCKED (MySQL 8+).
     */
    public function compile_queue_next_job(bool $filterByQueue = false): string
    {
        return "
        SELECT *
        FROM mucrm_jobs

        WHERE
        (
            reserved_at IS NULL
            OR reserved_at <= :expired
        )

        AND available_at <= :now
        " . ($filterByQueue ? 'AND queue = :queue' : '') . "

        ORDER BY id ASC

        LIMIT 1

        FOR UPDATE SKIP LOCKED
    ";
    }

    /**
     * Para MySQL, o lock pessímista é expresso como FOR UPDATE ao final do SELECT.
     * Deve ser utilizado dentro de uma transação (DB::transaction).
     */
    public function compile_lock(\MUCRM\engine\eloquent\builder $query): string
    {
        return $query->useLock ? ' FOR UPDATE' : '';
    }
}
