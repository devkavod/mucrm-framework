<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\builder;

/**
 * Retention: the model says what is past its deadline, and php mucrm model:prune deletes it.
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
 * Each record is deleted through the model's delete(): events run (the audit
 * log records it) and, with soft_deletes, the row is removed for real (force_delete),
 * including rows already in the trash.
 *
 * model:prune joins cron:run on its own (config system.prune.schedule, default 03:00)
 * when the app has any model using this trait.
 */
trait prunable
{
    /** Query for records that can already be deleted. */
    abstract public function prunable(): builder;

    /**
     * Deletes, in batches, everything prunable() returns. Returns how many were removed.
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

            // A listener that cancels the delete would hand back the same records
            // forever: if the batch deleted nothing, stop.
            if ($deleted === 0 || count($records) < $chunk) {
                break;
            }
        }

        return $total;
    }

    /** How many records prune would delete right now (model:prune --pretend). */
    public static function prunable_count(): int
    {
        return static::prunable_query()->count();
    }

    /** Called before each record is deleted. */
    protected function pruning(): void
    {
    }

    /** prunable() including the trash, when the model uses soft_deletes. */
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
