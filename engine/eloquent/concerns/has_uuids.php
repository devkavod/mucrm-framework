<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\support\str;

/**
 * Chave primária UUID gerada automaticamente na criação do model.
 *
 *   class order extends schema
 *   {
 *       use has_uuids;
 *   }
 *
 * A chave passa a ser string e não incremental; um valor já preenchido é mantido.
 */
trait has_uuids
{
    /**
     * Chamado pelo model na inicialização (convenção boot{nome_da_trait}): gera o UUID
     * no evento creating, quando a chave estiver vazia.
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
     * A chave não é autoincremento.
     */
    public function get_incrementing(): bool
    {
        return false;
    }

    /**
     * A chave é do tipo string.
     */
    public function get_key_type(): string
    {
        return 'string';
    }
}
