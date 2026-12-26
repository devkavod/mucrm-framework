<?php

namespace MUCRM\engine\schema;

/**
 * Column created by foreignId() or foreignUuid(), with short ways to create the foreign key:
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

    /** Creates the foreign key to this column; finish with ->on('table'). */
    public function references(string $column): foreign_key_definition
    {
        return $this->blueprint->foreign($this->name)->references($column);
    }

    /** Creates the foreign key and says what happens when the referenced row is deleted. */
    public function on_delete(string $action): foreign_key_definition
    {
        return $this->constrained()->on_delete($action);
    }

    /** The same as on_delete(). */
    public function onDelete(string $action): foreign_key_definition
    {
        return $this->on_delete($action);
    }

    /** Creates the foreign key and says what happens when the referenced key changes. */
    public function on_update(string $action): foreign_key_definition
    {
        return $this->constrained()->on_update($action);
    }

    /** The same as on_update(). */
    public function onUpdate(string $action): foreign_key_definition
    {
        return $this->on_update($action);
    }

    /** Creates the foreign key: deleting the referenced row deletes these rows too. */
    public function cascade_on_delete(): foreign_key_definition
    {
        return $this->constrained()->cascade_on_delete();
    }

    /** The same as cascade_on_delete(). */
    public function cascadeOnDelete(): foreign_key_definition
    {
        return $this->cascade_on_delete();
    }

    /** Creates the foreign key: changing the referenced key changes these rows too. */
    public function cascade_on_update(): foreign_key_definition
    {
        return $this->constrained()->cascade_on_update();
    }

    /** The same as cascade_on_update(). */
    public function cascadeOnUpdate(): foreign_key_definition
    {
        return $this->cascade_on_update();
    }

    /** Creates the foreign key: deleting the referenced row leaves this column null. */
    public function null_on_delete(): foreign_key_definition
    {
        return $this->constrained()->null_on_delete();
    }

    /** The same as null_on_delete(). */
    public function nullOnDelete(): foreign_key_definition
    {
        return $this->null_on_delete();
    }

    /** Creates the foreign key: the database refuses to delete a row that is still referenced. */
    public function restrict_on_delete(): foreign_key_definition
    {
        return $this->constrained()->restrict_on_delete();
    }

    /** The same as restrict_on_delete(). */
    public function restrictOnDelete(): foreign_key_definition
    {
        return $this->restrict_on_delete();
    }

    /** Creates the foreign key with ON DELETE NO ACTION: a row still referenced cannot be deleted. */
    public function no_action_on_delete(): foreign_key_definition
    {
        return $this->constrained()->no_action_on_delete();
    }

    /** The same as no_action_on_delete(). */
    public function noActionOnDelete(): foreign_key_definition
    {
        return $this->no_action_on_delete();
    }
}
