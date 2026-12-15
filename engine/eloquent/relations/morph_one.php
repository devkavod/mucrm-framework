<?php

namespace MUCRM\engine\eloquent\relations;

/**
 * One-to-one polymorphic relation: like morph_many, but returns a single record.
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

    public function get()
    {
        return $this->query->first();
    }
}
