<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\support\str;

/**
 * Auto-generated UUID primary key when the model is created.
 *
 *   class order extends schema
 *   {
 *       use has_uuids;
 *   }
 *
 * The key becomes a string and is not incremental; a value already set is kept.
 */
trait has_uuids
{
    /**
     * Called by the model during boot (boot{trait_name} convention): generates the UUID
     * on the creating event when the key is empty.
     */
    public static function boothas_uuids()
    {
        static::creating(function ($model) {
            if (empty($model->{$model->get_key_name()})) {
                $model->set_attribute($model->get_key_name(), str::uuid());
            }
        });
    }

    /**
     * The key is not auto-incrementing.
     */
    public function get_incrementing(): bool
    {
        return false;
    }

    /**
     * The key type is string.
     */
    public function get_key_type(): string
    {
        return 'string';
    }
}
