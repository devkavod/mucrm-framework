<?php

namespace MUCRM\engine\database\migrations;

use MUCRM\engine\database\connection;
use PDO;

/**
 * Lock kept in the database while migrations run. The file storage/framework/migrate.lock only
 * protects one machine; this one also stops a second server that deploys at the same moment.
 *
 * It belongs to the connection: if the process dies, the database releases the lock.
 */
final class migration_lock
{
    /** Fixed number that identifies this lock in PostgreSQL. */
    private const PGSQL_KEY = 772251;

    private function __construct(private readonly PDO $pdo, private readonly string $driver)
    {
    }

    /**
     * @throws migrator_exception When another process is running migrations on this database.
     */
    public static function acquire(): self
    {
        $db   = connection::get_instance();
        $lock = new self($db->getPdo(), $db->driver_name());

        $acquired = match ($lock->driver) {
            // On MySQL the lock is valid for the whole server, so its name includes the database (as a hash, because the limit is 64 characters).
            'mysql' => $lock->scalar("SELECT GET_LOCK(CONCAT('mucrm_migrate_', MD5(DATABASE())), 0)") === 1,
            'pgsql' => $lock->scalar('SELECT CASE WHEN pg_try_advisory_lock(' . self::PGSQL_KEY . ', hashtext(current_schema())) THEN 1 ELSE 0 END') === 1,
            default => $lock->scalar(
                "SET NOCOUNT ON; DECLARE @result int; EXEC @result = sp_getapplock @Resource = 'mucrm_migrate',"
                . " @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 0; SELECT @result"
            ) >= 0,
        };

        if (!$acquired) {
            throw new migrator_exception('Outro processo está executando migrations neste banco. Espere terminar e tente de novo.');
        }

        return $lock;
    }

    /** Releases the lock. */
    public function release(): void
    {
        try {
            match ($this->driver) {
                'mysql' => $this->scalar("SELECT RELEASE_LOCK(CONCAT('mucrm_migrate_', MD5(DATABASE())))"),
                'pgsql' => $this->scalar('SELECT CASE WHEN pg_advisory_unlock(' . self::PGSQL_KEY . ', hashtext(current_schema())) THEN 1 ELSE 0 END'),
                default => $this->pdo->exec("EXEC sp_releaseapplock @Resource = 'mucrm_migrate', @LockOwner = 'Session'"),
            };
        } catch (\PDOException) {
            // The connection was lost: the database has already released the lock.
        }
    }

    /** Value returned by the SQL, or -1 when it returned none. */
    private function scalar(string $sql): int
    {
        $statement = $this->pdo->query($sql);

        // FreeTDS first gives an empty answer, for the EXEC, and only then the one of the SELECT.
        while ($statement->columnCount() === 0 && $statement->nextRowset()) {
            continue;
        }

        $value = $statement->columnCount() > 0 ? $statement->fetchColumn() : false;
        $statement->closeCursor();

        return $value === false || $value === null ? -1 : (int) $value;
    }
}
