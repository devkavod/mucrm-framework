<?php

namespace MUCRM\engine\cache;

/**
 * A store that can release a lock taken with add_seconds(), but only if the lock is still yours.
 *
 *   $owner = bin2hex(random_bytes(8));
 *
 *   if ($store->add_seconds('close-month', $owner, 30)) {
 *       ...
 *       $store->forget_if('close-month', $owner);
 *   }
 *
 * With forget(), a process that took longer than the lock would delete the next process's lock.
 * It is a separate interface so that a store written by the app works without this method.
 */
interface releases_locks
{
    /**
     * Deletes the key if its value is $value. No other process can change it in between.
     *
     * @param mixed $value
     * @return bool false when the key expired or has another value (nothing is deleted).
     */
    public function forget_if(string $key, $value): bool;
}
