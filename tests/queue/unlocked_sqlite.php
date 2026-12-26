<?php

namespace MUCRM\Tests\queue;

use PDO;

/**
 * SQLite que se apresenta como MySQL, com o FOR UPDATE tirado da consulta: num processo
 * só, a reserva não precisa dele. A disputa entre workers está em queue_processes_live_test.
 */
class unlocked_sqlite extends PDO
{
    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        return parent::prepare((string) preg_replace('/\s+FOR UPDATE( SKIP LOCKED)?\s*$/', '', $query), $options);
    }
}
