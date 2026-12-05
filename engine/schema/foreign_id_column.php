<?php

namespace MUCRM\engine\schema;

final class foreign_id_column extends column_definition
{
    private blueprint $blueprint;

    public function __construct(blueprint $blueprint, string $name, string $type = 'foreignId')
    {
        $attributes = $type === 'foreignId' ? ['unsigned' => true] : [];

        parent::__construct($name, $type, $attributes);
        $this->blueprint = $blueprint;
    }

    public function constrained(?string $table = null, string $column = 'id'): foreign_key_definition
    {
        return $this->blueprint->foreign($this->name)->constrained($table, $column);
    }

    public function references(string $column): foreign_key_definition
    {
        return $this->blueprint->foreign($this->name)->references($column);
    }

    public function on_delete(string $action): foreign_key_definition
    {
        return $this->constrained()->on_delete($action);
    }

    public function onDelete(string $action): foreign_key_definition
    {
        return $this->on_delete($action);
    }

    public function on_update(string $action): foreign_key_definition
    {
        return $this->constrained()->on_update($action);
    }

    public function onUpdate(string $action): foreign_key_definition
    {
        return $this->on_update($action);
    }

    public function cascade_on_delete(): foreign_key_definition
    {
        return $this->constrained()->cascade_on_delete();
    }

    public function cascadeOnDelete(): foreign_key_definition
    {
        return $this->cascade_on_delete();
    }

    public function cascade_on_update(): foreign_key_definition
    {
        return $this->constrained()->cascade_on_update();
    }

    public function cascadeOnUpdate(): foreign_key_definition
    {
        return $this->cascade_on_update();
    }

    public function null_on_delete(): foreign_key_definition
    {
        return $this->constrained()->null_on_delete();
    }

    public function nullOnDelete(): foreign_key_definition
    {
        return $this->null_on_delete();
    }

    public function restrict_on_delete(): foreign_key_definition
    {
        return $this->constrained()->restrict_on_delete();
    }

    public function restrictOnDelete(): foreign_key_definition
    {
        return $this->restrict_on_delete();
    }

    public function no_action_on_delete(): foreign_key_definition
    {
        return $this->constrained()->no_action_on_delete();
    }

    public function noActionOnDelete(): foreign_key_definition
    {
        return $this->no_action_on_delete();
    }
}
