<?php

namespace MUCRM\engine\schema;

final class foreign_key_definition
{
    /** @var list<string> */
    public array $columns;

    public ?string $name = null;

    /** @var list<string> */
    public array $references = ['id'];

    public ?string $on = null;

    public ?string $onDelete = null;

    public ?string $onUpdate = null;

    /**
     * @param list<string>|string $columns
     */
    public function __construct(array|string $columns, ?string $name = null)
    {
        $list = is_array($columns) ? $columns : [$columns];

        $this->columns = array_map(
            static fn (string $column): string => identifier::assert($column, 'coluna FK'),
            $list
        );
        $this->name = $name;
    }

    /**
     * @param list<string>|string $columns
     */
    public function references(array|string $columns): self
    {
        $list = is_array($columns) ? $columns : [$columns];

        $this->references = array_map(
            static fn (string $column): string => identifier::assert($column, 'coluna referenciada'),
            $list
        );

        return $this;
    }

    public function on(string $table): self
    {
        $this->on = identifier::assert($table, 'tabela referenciada');

        return $this;
    }

    public function on_delete(string $action): self
    {
        $this->onDelete = strtoupper($action);

        return $this;
    }

    public function onDelete(string $action): self
    {
        return $this->on_delete($action);
    }

    public function on_update(string $action): self
    {
        $this->onUpdate = strtoupper($action);

        return $this;
    }

    public function onUpdate(string $action): self
    {
        return $this->on_update($action);
    }

    public function constrained(?string $table = null, string $column = 'id'): self
    {
        if ($table === null) {
            $first = $this->columns[0] ?? 'id';

            if (str_ends_with($first, '_id')) {
                $table = substr($first, 0, -3) . 's';
            } elseif (str_ends_with($first, '_uuid')) {
                $table = substr($first, 0, -5) . 's';
            } else {
                $table = $first . 's';
            }
        }

        return $this->on($table)->references($column);
    }

    public function cascade_on_delete(): self
    {
        return $this->on_delete('cascade');
    }

    public function cascadeOnDelete(): self
    {
        return $this->cascade_on_delete();
    }

    public function cascade_on_update(): self
    {
        return $this->on_update('cascade');
    }

    public function cascadeOnUpdate(): self
    {
        return $this->cascade_on_update();
    }

    public function restrict_on_delete(): self
    {
        return $this->on_delete('restrict');
    }

    public function restrictOnDelete(): self
    {
        return $this->restrict_on_delete();
    }

    public function restrict_on_update(): self
    {
        return $this->on_update('restrict');
    }

    public function restrictOnUpdate(): self
    {
        return $this->restrict_on_update();
    }

    public function null_on_delete(): self
    {
        return $this->on_delete('set null');
    }

    public function nullOnDelete(): self
    {
        return $this->null_on_delete();
    }

    public function no_action_on_delete(): self
    {
        return $this->on_delete('no action');
    }

    public function noActionOnDelete(): self
    {
        return $this->no_action_on_delete();
    }
}
