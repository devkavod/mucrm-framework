<?php

namespace MUCRM\engine\schema;

/**
 * Coluna criada por foreignId()/foreignUuid(), com atalhos para criar a chave estrangeira:
 *
 *   $table->foreignUuid('account_id')->constrained('accounts')->cascade_on_delete();
 */
final class foreign_id_column extends column_definition
{
    private blueprint $blueprint;

    /**
     * @param blueprint $blueprint Tabela da coluna.
     * @param string    $name      Nome da coluna.
     * @param string    $type      foreignId ou foreignUuid.
     */
    public function __construct(blueprint $blueprint, string $name, string $type = 'foreignId')
    {
        $attributes = $type === 'foreignId' ? ['unsigned' => true] : [];

        parent::__construct($name, $type, $attributes);
        $this->blueprint = $blueprint;
    }

    /**
     * Cria a chave estrangeira para a tabela informada ou deduzida do nome
     * (user_id → users).
     *
     * @param string|null $table  Tabela referenciada.
     * @param string      $column Coluna referenciada.
     */
    public function constrained(?string $table = null, string $column = 'id'): foreign_key_definition
    {
        return $this->blueprint->foreign($this->name)->constrained($table, $column);
    }

    /** Cria a chave estrangeira apontando para a coluna; complete com ->on('tabela'). */
    public function references(string $column): foreign_key_definition
    {
        return $this->blueprint->foreign($this->name)->references($column);
    }

    /** Cria a chave estrangeira (constrained()) com a ação ON DELETE informada. */
    public function on_delete(string $action): foreign_key_definition
    {
        return $this->constrained()->on_delete($action);
    }

    /** Alias de on_delete(). */
    public function onDelete(string $action): foreign_key_definition
    {
        return $this->on_delete($action);
    }

    /** Cria a chave estrangeira (constrained()) com a ação ON UPDATE informada. */
    public function on_update(string $action): foreign_key_definition
    {
        return $this->constrained()->on_update($action);
    }

    /** Alias de on_update(). */
    public function onUpdate(string $action): foreign_key_definition
    {
        return $this->on_update($action);
    }

    /** Cria a chave estrangeira com ON DELETE CASCADE. */
    public function cascade_on_delete(): foreign_key_definition
    {
        return $this->constrained()->cascade_on_delete();
    }

    /** Alias de cascade_on_delete(). */
    public function cascadeOnDelete(): foreign_key_definition
    {
        return $this->cascade_on_delete();
    }

    /** Cria a chave estrangeira com ON UPDATE CASCADE. */
    public function cascade_on_update(): foreign_key_definition
    {
        return $this->constrained()->cascade_on_update();
    }

    /** Alias de cascade_on_update(). */
    public function cascadeOnUpdate(): foreign_key_definition
    {
        return $this->cascade_on_update();
    }

    /** Cria a chave estrangeira com ON DELETE SET NULL. */
    public function null_on_delete(): foreign_key_definition
    {
        return $this->constrained()->null_on_delete();
    }

    /** Alias de null_on_delete(). */
    public function nullOnDelete(): foreign_key_definition
    {
        return $this->null_on_delete();
    }

    /** Cria a chave estrangeira com ON DELETE RESTRICT. */
    public function restrict_on_delete(): foreign_key_definition
    {
        return $this->constrained()->restrict_on_delete();
    }

    /** Alias de restrict_on_delete(). */
    public function restrictOnDelete(): foreign_key_definition
    {
        return $this->restrict_on_delete();
    }

    /** Cria a chave estrangeira com ON DELETE NO ACTION. */
    public function no_action_on_delete(): foreign_key_definition
    {
        return $this->constrained()->no_action_on_delete();
    }

    /** Alias de no_action_on_delete(). */
    public function noActionOnDelete(): foreign_key_definition
    {
        return $this->no_action_on_delete();
    }
}
