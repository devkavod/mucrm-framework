<?php

namespace MUCRM\engine\schema;

/**
 * Foreign key of a table: the value of the column must exist in another table.
 *
 *   $table->foreign('account_id')->references('id')->on('accounts')->cascade_on_delete();
 */
final class foreign_key_definition
{
    /** @var list<string> Columns of this table. */
    public array $columns;

    public ?string $name = null;

    /** @var list<string> Columns of the referenced table. */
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
     * Referenced column or columns.
     *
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

    /** What happens to these rows when the referenced row is deleted: cascade, set null, restrict or no action. */
    public function on_delete(string $action): self
    {
        $this->onDelete = strtoupper($action);

        return $this;
    }

    /** The same as on_delete(). */
    public function onDelete(string $action): self
    {
        return $this->on_delete($action);
    }

    /** What happens to these rows when the referenced key changes: cascade, set null, restrict or no action. */
    public function on_update(string $action): self
    {
        $this->onUpdate = strtoupper($action);

        return $this;
    }

    /** The same as on_update(). */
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

    /** Deleting the referenced row deletes these rows too (ON DELETE CASCADE). */
    public function cascade_on_delete(): self
    {
        return $this->on_delete('cascade');
    }

    /** The same as cascade_on_delete(). */
    public function cascadeOnDelete(): self
    {
        return $this->cascade_on_delete();
    }

    /** Changing the referenced key changes these rows too (ON UPDATE CASCADE). */
    public function cascade_on_update(): self
    {
        return $this->on_update('cascade');
    }

    /** The same as cascade_on_update(). */
    public function cascadeOnUpdate(): self
    {
        return $this->cascade_on_update();
    }

    /** The database refuses to delete a row that is still referenced (ON DELETE RESTRICT). */
    public function restrict_on_delete(): self
    {
        return $this->on_delete('restrict');
    }

    /** The same as restrict_on_delete(). */
    public function restrictOnDelete(): self
    {
        return $this->restrict_on_delete();
    }

    /** The database refuses to change a key that is still referenced (ON UPDATE RESTRICT). */
    public function restrict_on_update(): self
    {
        return $this->on_update('restrict');
    }

    /** The same as restrict_on_update(). */
    public function restrictOnUpdate(): self
    {
        return $this->restrict_on_update();
    }

    /** Deleting the referenced row leaves this column null (ON DELETE SET NULL). */
    public function null_on_delete(): self
    {
        return $this->on_delete('set null');
    }

    /** The same as null_on_delete(). */
    public function nullOnDelete(): self
    {
        return $this->null_on_delete();
    }

    /** ON DELETE NO ACTION: a row that is still referenced cannot be deleted. */
    public function no_action_on_delete(): self
    {
        return $this->on_delete('no action');
    }

    /** The same as no_action_on_delete(). */
    public function noActionOnDelete(): self
    {
        return $this->no_action_on_delete();
    }
}
