<?php

namespace MUCRM\engine\eloquent\query;

/**
 * Gramática PostgreSQL
 *
 * Implementa a compilação de queries SQL compatível com PostgreSQL.
 */
class postgre_grammar extends grammar
{
    /**
     * Envolve o identificador com aspas duplas: "coluna".
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    /**
     * Monta o SELECT com as colunas já sanitizadas pelo sanitize_identifier().
     * NÃO chamar wrap() novamente — as colunas já carregam aspas ao chegar aqui.
     * PostgreSQL não precisa de TOP N — paginação é feita via LIMIT/OFFSET.
     */
    protected function compile_columns(\MUCRM\engine\eloquent\builder $query): string
    {
        return $this->select_keyword($query) . implode(', ', $query->get_columns());
    }

    /**
     * INSERT ... ON CONFLICT (chave) DO UPDATE SET col = EXCLUDED.col.
     * Sem coluna para atualizar: ON CONFLICT (chave) DO NOTHING.
     * A chave precisa ter um índice único (ou ser a PK).
     */
    public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string
    {
        $sql = $this->compile_insert_many($table, $columns, $rows) . ' ON CONFLICT (' . implode(', ', $uniqueBy) . ')';

        if ($update === []) {
            return $sql . ' DO NOTHING';
        }

        $sets = [];

        foreach ($update as $column) {
            $sets[] = "{$column} = EXCLUDED.{$column}";
        }

        return $sql . ' DO UPDATE SET ' . implode(', ', $sets);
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
     * Usa FOR UPDATE SKIP LOCKED.
     */
    public function compile_queue_next_job(bool $filterByQueue = false): string
    {
        return "
        SELECT *
        FROM queue_jobs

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
     * Para PostgreSQL, o lock pessimista é expresso como FOR UPDATE ao final do SELECT.
     * Deve ser utilizado dentro de uma transação (DB::transaction).
     */
    public function compile_lock(\MUCRM\engine\eloquent\builder $query): string
    {
        return $query->useLock ? ' FOR UPDATE' : '';
    }

    /**
     * PostgreSQL: EXTRACT(DAY|MONTH|YEAR FROM coluna).
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return 'EXTRACT(' . strtoupper($part) . " FROM {$column})";
    }

    /**
     * PostgreSQL não compara texto com inteiro ("operator does not exist").
     */
    public function cast_as_text(string $column): string
    {
        return "CAST({$column} AS TEXT)";
    }

    /**
     * PostgreSQL: LIKE já diferencia maiúsculas; sem diferenciar usa ILIKE.
     */
    protected function compile_like(string $column, bool $not, bool $case_sensitive): string
    {
        $operator = $case_sensitive ? 'LIKE' : 'ILIKE';

        return "{$column} " . ($not ? 'NOT ' : '') . "{$operator} ?";
    }
}
