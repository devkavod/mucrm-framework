<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Soft delete: delete() sets the deleted_at column instead of removing the row.
 *
 *   class product extends schema
 *   {
 *       use soft_deletes;
 *   }
 *
 *   $product->delete();                 // UPDATE products SET deleted_at = now
 *   product::all();                     // only rows that are not deleted
 *   product::with_deleted()->get();     // all of them
 *   product::only_deleted()->get();     // trash only
 *   $product->restore();                // deleted_at goes back to NULL
 *   $product->force_delete();           // a real DELETE
 *   $product->trashed();                // true when it is in the trash
 *
 * The table needs the column: $table->soft_deletes() in the migration.
 * For another column name, declare it on the model: const DELETED_AT = 'removido_em';
 */
trait soft_deletes
{
    /**
     * true while force_delete() is running: delete() then removes the row for real.
     */
    protected bool $forceDeleting = false;

    /**
     * Name of the column that stores the deletion date.
     */
    public function get_deleted_at_column(): string
    {
        return defined(static::class . '::DELETED_AT') ? static::DELETED_AT : 'deleted_at';
    }

    /**
     * Every query on the model starts out filtering deleted records.
     */
    public function new_query(): \MUCRM\engine\eloquent\builder
    {
        return parent::new_query()->use_soft_deletes($this->get_deleted_at_column());
    }

    /**
     * Marks the record as deleted (UPDATE deleted_at). The model stays
     * around: trashed() becomes true and restore() undoes it.
     */
    public function delete()
    {
        if ($this->forceDeleting) {
            return parent::delete();
        }

        static::boot_if_not_booted();

        if ($this->fire_event('deleting') === false) {
            return false;
        }

        $id = $this->{$this->primaryKey} ?? null;

        if (!$id) {
            throw new \Exception("Primary key não encontrada.");
        }

        $now     = date('Y-m-d\TH:i:s');
        $columns = [$this->get_deleted_at_column() => $now];

        if ($this->timestamps) {
            $columns[$this->updatedAt] = $now;
        }

        // new_base_query() has no soft-delete filter: it updates by key.
        $result = $this->new_base_query()->update($columns, $id);

        if ($result) {
            foreach ($columns as $column => $value) {
                $this->attributes[$column] = $value;
                $this->original[$column]   = $value;
            }

            $this->fire_event('deleted');
        }

        static::forget_cache($id);

        return $result;
    }

    /**
     * Deletes the row for real (DELETE), ignoring soft delete.
     */
    public function force_delete(): bool
    {
        $this->forceDeleting = true;

        try {
            return (bool) $this->delete();
        } finally {
            $this->forceDeleting = false;
        }
    }

    /**
     * Takes the record out of the trash (deleted_at = NULL).
     * Fires the restoring and restored events.
     */
    public function restore(): bool
    {
        static::boot_if_not_booted();

        if ($this->fire_event('restoring') === false) {
            return false;
        }

        $this->attributes[$this->get_deleted_at_column()] = null;
        $this->exists = true;

        $result = $this->save();

        if ($result) {
            $this->fire_event('restored');
        }

        return $result;
    }

    /**
     * Whether the record is deleted (in the trash).
     */
    public function trashed(): bool
    {
        return !empty($this->attributes[$this->get_deleted_at_column()]);
    }

    /**
     * Registers a callback for the 'restoring' event (before restore; false cancels).
     */
    public static function restoring($callback)
    {
        static::register_event('restoring', $callback);
    }

    /**
     * Registers a callback for the 'restored' event (after restore).
     */
    public static function restored($callback)
    {
        static::register_event('restored', $callback);
    }
}
