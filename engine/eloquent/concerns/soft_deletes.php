<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Soft delete: delete() marca a coluna deleted_at em vez de apagar a linha.
 *
 *   class product extends schema
 *   {
 *       use soft_deletes;
 *   }
 *
 *   $product->delete();                 // UPDATE products SET deleted_at = agora
 *   product::all();                     // só os não excluídos
 *   product::with_deleted()->get();     // todos
 *   product::only_deleted()->get();     // só a lixeira
 *   $product->restore();                // deleted_at volta a NULL
 *   $product->force_delete();           // DELETE de verdade
 *   $product->trashed();                // true se está na lixeira
 *
 * A tabela precisa da coluna: $table->soft_deletes() na migration.
 * Para outro nome de coluna, declare no model: const DELETED_AT = 'removido_em';
 */
trait soft_deletes
{
    /**
     * true enquanto force_delete() roda: delete() passa a apagar de verdade.
     */
    protected bool $forceDeleting = false;

    /**
     * Nome da coluna que guarda a data da exclusão.
     */
    public function get_deleted_at_column(): string
    {
        return defined(static::class . '::DELETED_AT') ? static::DELETED_AT : 'deleted_at';
    }

    /**
     * Toda query do model já nasce filtrando os registros excluídos.
     */
    public function new_query(): \MUCRM\engine\eloquent\builder
    {
        return parent::new_query()->use_soft_deletes($this->get_deleted_at_column());
    }

    /**
     * Marca o registro como excluído (UPDATE deleted_at). O model continua
     * existindo: trashed() passa a ser true e restore() desfaz.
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

        // new_base_query() não tem o filtro de soft delete: atualiza pela chave.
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
     * Apaga a linha de verdade (DELETE), ignorando o soft delete.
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
     * Tira o registro da lixeira (deleted_at = NULL).
     * Dispara os eventos restoring/restored.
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
     * Indica se o registro está excluído (na lixeira).
     */
    public function trashed(): bool
    {
        return !empty($this->attributes[$this->get_deleted_at_column()]);
    }

    /**
     * Registra um callback para o evento 'restoring' (antes de restaurar; false cancela).
     */
    public static function restoring($callback)
    {
        static::register_event('restoring', $callback);
    }

    /**
     * Registra um callback para o evento 'restored' (depois de restaurar).
     */
    public static function restored($callback)
    {
        static::register_event('restored', $callback);
    }
}
