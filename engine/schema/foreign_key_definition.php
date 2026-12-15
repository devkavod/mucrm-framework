<?php

namespace MUCRM\engine\schema;

/**
 * Foreign key on a blueprint.
 *
 *   $table->foreign('account_id')->references('id')->on('accounts')->cascade_on_delete();
 */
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
     * @param list<string>|string $columns Local column or columns.
     * @param string|null         $name    Constraint name; null uses the default name.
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

    /** Referenced table. */
    public function on(string $table): self
    {
        $this->on = identifier::assert($table, 'tabela referenciada');

        return $this;
    }

    /** ON DELETE action (cascade, set null, restrict, no action). */
    public function on_delete(string $action): self
    {
        $this->onDelete = strtoupper($action);

        return $this;
    }

    /** Alias of on_delete(). */
    public function onDelete(string $action): self
    {
        return $this->on_delete($action);
    }

    /** ON UPDATE action (cascade, set null, restrict, no action). */
    public function on_update(string $action): self
    {
        $this->onUpdate = strtoupper($action);

        return $this;
    }

    /** Alias of on_update(). */
    public function onUpdate(string $action): self
    {
        return $this->on_update($action);
    }

    /**
     * Sets the referenced table and column. With no table, guesses it from the
     * column name (user_id → users, user_uuid → users).
     *
     * @param string|null $table  Referenced table.
     * @param string      $column Referenced column.
     */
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

    /** ON DELETE CASCADE. */
    public function cascade_on_delete(): self
    {
        return $this->on_delete('cascade');
    }

    /** Alias of cascade_on_delete(). */
    public function cascadeOnDelete(): self
    {
        return $this->cascade_on_delete();
    }

    /** ON UPDATE CASCADE. */
    public function cascade_on_update(): self
    {
        return $this->on_update('cascade');
    }

    /** Alias of cascade_on_update(). */
    public function cascadeOnUpdate(): self
    {
        return $this->cascade_on_update();
    }

    /** ON DELETE RESTRICT. */
    public function restrict_on_delete(): self
    {
        return $this->on_delete('restrict');
    }

    /** Alias of restrict_on_delete(). */
    public function restrictOnDelete(): self
    {
        return $this->restrict_on_delete();
    }

    /** ON UPDATE RESTRICT. */
    public function restrict_on_update(): self
    {
        return $this->on_update('restrict');
    }

    /** Alias of restrict_on_update(). */
    public function restrictOnUpdate(): self
    {
        return $this->restrict_on_update();
    }

    /** ON DELETE SET NULL. */
    public function null_on_delete(): self
    {
        return $this->on_delete('set null');
    }

    /** Alias of null_on_delete(). */
    public function nullOnDelete(): self
    {
        return $this->null_on_delete();
    }

    /** ON DELETE NO ACTION. */
    public function no_action_on_delete(): self
    {
        return $this->on_delete('no action');
    }

    /** Alias of no_action_on_delete(). */
    public function noActionOnDelete(): self
    {
        return $this->no_action_on_delete();
    }
}
