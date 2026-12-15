<?php

namespace MUCRM\engine\schema;

/**
 * Column created by foreignId() or foreignUuid(), with shortcuts for the foreign key:
 *
 *   $table->foreignUuid('account_id')->constrained('accounts')->cascade_on_delete();
 */
final class foreign_id_column extends column_definition
{
    private blueprint $blueprint;

    /**
     * @param blueprint $blueprint Table the column belongs to.
     * @param string    $name      Column name.
     * @param string    $type      foreignId or foreignUuid.
     */
    public function __construct(blueprint $blueprint, string $name, string $type = 'foreignId')
    {
        $attributes = $type === 'foreignId' ? ['unsigned' => true] : [];

        parent::__construct($name, $type, $attributes);
        $this->blueprint = $blueprint;
    }

    /**
     * Creates the foreign key for the given table, or one guessed from the name
     * (user_id → users).
     *
     * @param string|null $table  Referenced table.
     * @param string      $column Referenced column.
     */
    public function constrained(?string $table = null, string $column = 'id'): foreign_key_definition
    {
        return $this->blueprint->foreign($this->name)->constrained($table, $column);
    }

    /** Creates the foreign key pointing at the column; finish with ->on('table'). */
    public function references(string $column): foreign_key_definition
    {
        return $this->blueprint->foreign($this->name)->references($column);
    }

    /** Creates the foreign key (constrained()) with the given ON DELETE action. */
    public function on_delete(string $action): foreign_key_definition
    {
        return $this->constrained()->on_delete($action);
    }

    /** Alias of on_delete(). */
    public function onDelete(string $action): foreign_key_definition
    {
        return $this->on_delete($action);
    }

    /** Creates the foreign key (constrained()) with the given ON UPDATE action. */
    public function on_update(string $action): foreign_key_definition
    {
        return $this->constrained()->on_update($action);
    }

    /** Alias of on_update(). */
    public function onUpdate(string $action): foreign_key_definition
    {
        return $this->on_update($action);
    }

    /** Creates the foreign key with ON DELETE CASCADE. */
    public function cascade_on_delete(): foreign_key_definition
    {
        return $this->constrained()->cascade_on_delete();
    }

    /** Alias of cascade_on_delete(). */
    public function cascadeOnDelete(): foreign_key_definition
    {
        return $this->cascade_on_delete();
    }

    /** Creates the foreign key with ON UPDATE CASCADE. */
    public function cascade_on_update(): foreign_key_definition
    {
        return $this->constrained()->cascade_on_update();
    }

    /** Alias of cascade_on_update(). */
    public function cascadeOnUpdate(): foreign_key_definition
    {
        return $this->cascade_on_update();
    }

    /** Creates the foreign key with ON DELETE SET NULL. */
    public function null_on_delete(): foreign_key_definition
    {
        return $this->constrained()->null_on_delete();
    }

    /** Alias of null_on_delete(). */
    public function nullOnDelete(): foreign_key_definition
    {
        return $this->null_on_delete();
    }

    /** Creates the foreign key with ON DELETE RESTRICT. */
    public function restrict_on_delete(): foreign_key_definition
    {
        return $this->constrained()->restrict_on_delete();
    }

    /** Alias of restrict_on_delete(). */
    public function restrictOnDelete(): foreign_key_definition
    {
        return $this->restrict_on_delete();
    }

    /** Creates the foreign key with ON DELETE NO ACTION. */
    public function no_action_on_delete(): foreign_key_definition
    {
        return $this->constrained()->no_action_on_delete();
    }

    /** Alias of no_action_on_delete(). */
    public function noActionOnDelete(): foreign_key_definition
    {
        return $this->no_action_on_delete();
    }
}
