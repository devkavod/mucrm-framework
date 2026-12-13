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
 * 4) Busca de jobs na fila via FOR UPDATE SKIP LOCKED (MySQL 8.0.1+ e MariaDB 10.6+).
 *    Em servidores mais antigos usa só FOR UPDATE: workers simultâneos esperam um pelo
 *    outro em vez de pular o job reservado.
 */
class mysql_grammar extends grammar
{
    /** Se a busca de jobs usa SKIP LOCKED. */
    private bool $skipLocked = true;

    /**
     * @param bool $skipLocked Use false em servidores sem SKIP LOCKED
     *                         (ver supports_skip_locked()).
     */
    public function __construct(bool $skipLocked = true)
    {
        $this->skipLocked = $skipLocked;
    }

    /**
     * Indica se o servidor aceita SKIP LOCKED: MySQL 8.0.1+ ou MariaDB 10.6+.
     *
     * @param string $serverVersion Versão informada pelo servidor
     *                              (PDO::ATTR_SERVER_VERSION), ex: "8.0.36" ou
     *                              "10.4.32-MariaDB". Versão ilegível conta como suportada.
     */
    public static function supports_skip_locked(string $serverVersion): bool
    {
        if (preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $serverVersion, $m)) {
            return version_compare($m[1], '10.6.0', '>=');
        }

        if (preg_match('/^(\d+\.\d+\.\d+)/', $serverVersion, $m)) {
            return version_compare($m[1], '8.0.1', '>=');
        }

        return true;
    }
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
        return $this->select_keyword($query) . implode(', ', $query->get_columns());
    }

    /**
     * INSERT ... ON DUPLICATE KEY UPDATE col = VALUES(col).
     *
     * O MySQL decide pelo índice único ou pela PK da tabela; $uniqueBy só entra
     * quando não há coluna para atualizar (vira um UPDATE que não muda nada).
     * VALUES(col) funciona no MySQL 5.7/8 e no MariaDB.
     */
    public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string
    {
        $sets = [];

        foreach ($update as $column) {
            $sets[] = "{$column} = VALUES({$column})";
        }

        if ($sets === []) {
            $sets[] = "{$uniqueBy[0]} = {$uniqueBy[0]}";
        }

        return $this->compile_insert_many($table, $columns, $rows) . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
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
     * Usa FOR UPDATE SKIP LOCKED (MySQL 8.0.1+ e MariaDB 10.6+) ou, sem suporte,
     * FOR UPDATE.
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

        FOR UPDATE" . ($this->skipLocked ? ' SKIP LOCKED' : '') . "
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
