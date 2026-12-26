<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\builder;

/**
 * Deletes old records: the model says which ones are too old, and php mucrm model:prune deletes them.
 *
 *   class access_log extends model
 *   {
 *       use prunable;
 *
 *       // Access logs are kept for 180 days.
 *       public function prunable(): builder
 *       {
 *           return static::query()->where('created_at', '<', date('Y-m-d', strtotime('-180 days')));
 *       }
 *
 *       // Optional: runs before each record is deleted (delete the file, notify).
 *       protected function pruning(): void
 *       {
 *       }
 *   }
 *
 * Each record is deleted with the model's delete(), so the events run (and the audit
 * records it). With soft_deletes the row is really removed (force_delete),
 * including the ones already in the trash.
 *
 * cron:run calls model:prune by itself (config system.prune.schedule, default 03:00)
 * when any model of the app uses this trait.
 */
trait prunable
{
    /** Query for records that can already be deleted. */
    abstract public function prunable(): builder;

    /**
     * Deletes, in blocks, everything prunable() returns. Returns how many were deleted.
     */
    public static function prune_all(int $chunk = 1000): int
    {
        $chunk = max(1, $chunk);
        $total = 0;

        while (true) {
            $records = static::prunable_query()->limit($chunk)->get();

            if (count($records) === 0) {
                break;
            }

            $deleted = 0;

            foreach ($records as $record) {
                $record->pruning();

                $removed = method_exists($record, 'force_delete')
                    ? $record->force_delete()
                    : $record->delete();

                if ($removed) {
                    $deleted++;
                }
            }

            $total += $deleted;

            // If an event cancels the delete, the same records would come back forever.
            // So if nothing was deleted in this block, stop.
            if ($deleted === 0 || count($records) < $chunk) {
                break;
            }
        }

        return $total;
    }

    /** How many records would be deleted now (model:prune --pretend). */
    public static function prunable_count(): int
    {
        return static::prunable_query()->count();
    }

    /** Called before each record is deleted. */
    protected function pruning(): void
    {
    }

    /** The query of prunable() plus the records in the trash, when the model uses soft_deletes. */
    private static function prunable_query(): builder
    {
        $instance = new static();
        $query    = $instance->prunable();

        if (method_exists($instance, 'force_delete')) {
            $query = $query->with_deleted();
        }

        return $query;
    }
}
