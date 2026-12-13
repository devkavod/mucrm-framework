<?php

namespace MUCRM\engine\eloquent\relations;

/**
 * Relação polimórfica "um para um": como morph_many, mas devolve um registro.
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
