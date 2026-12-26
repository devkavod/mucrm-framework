<?php

namespace MUCRM\engine\eloquent\relations;

/**
 * One-to-one relation for a table shared by several models: like morph_many, but returns only one record.
 *
 *   class employee extends model
 *   {
 *       public function photo()
 *       {
 *           return $this->morph_one(image::class, 'imageable');
 *       }
 *   }
 */
class morph_one extends morph_many
{
    public function is_eager_many(): bool
    {
        return false;
    }

    /** Returns the related record, or null when there is none. */
    public function get()
    {
        return $this->query->first();
    }
}
