<?php

namespace MUCRM\Tests\support;

use PDO;

/**
 * Conexão SQLite em memória que se apresenta como outro driver.
 *
 * O Query builder escolhe a gramática (e o delimitador de identificadores)
 * a partir de PDO::ATTR_DRIVER_NAME. Este PDO devolve o driver simulado
 * ('mysql', 'sqlsrv', 'pgsql'), permitindo:
 *   - compilar o SQL de cada driver sem um servidor real;
 *   - executar no SQLite as condições cuja sintaxe é comum (SQLite aceita
 *     identificadores entre `crases` e [colchetes]).
 */
class fake_pdo extends PDO
{
    /** SQL de cada prepare() — usado para contar consultas (N+1, duplicadas). */
    public array $statements = [];

    public function __construct(private string $driver)
    {
        parent::__construct('sqlite::memory:');

        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->statements[] = $query;

        // O SQLite não conhece TOP: executa o mesmo SELECT com LIMIT.
        $query = preg_replace('/^SELECT (DISTINCT )?TOP (\d+) (.*)$/s', 'SELECT $1$3 LIMIT $2', $query);

        return parent::prepare($query, $options);
    }

    /** Zera o contador e devolve quantas consultas foram preparadas até aqui. */
    public function reset_statements(): int
    {
        $count            = count($this->statements);
        $this->statements = [];

        return $count;
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return $this->driver;
        }

        return parent::getAttribute($attribute);
    }
}
