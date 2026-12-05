<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\support\str;

trait has_uuids
{
    /**
     * O PHP chama automaticamente métodos que começam com 'boot' + Nome da Trait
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
     * Desativa o incremento numérico para este model
     */
    public function get_incrementing(): bool
    {
        return false;
    }

    /**
     * Define que o tipo da chave é string
     */
    public function get_key_type(): string
    {
        return 'string';
    }
}
