<?php

namespace MUCRM\engine\schema;

/**
 * A column of a table. The settings can be called one after the other:
 *
 *   $table->string('email', 150)->nullable()->unique();
 *   $table->integer('level')->default(1)->after('name');
 */
class column_definition
{
    public string $name;

    public string $type;

    /** @var array<string, mixed> Settings of the column (nullable, default, length...). */
    public array $attributes = [];

    public bool $change = false;

    /**
     * @param string               $name       Column name.
     * @param string               $type       Column type (string, integer, uuid…).
     * @param array<string, mixed> $attributes First settings.
     */
    public function __construct(string $name, string $type, array $attributes = [])
    {
        $this->name       = identifier::assert($name, 'coluna');
        $this->type       = $type;
        $this->attributes = $attributes;
    }

    /** Allows NULL in the column. */
    public function nullable(bool $value = true): self
    {
        $this->attributes['nullable'] = $value;

        return $this;
    }

    /** Default value: null, boolean, number, or text (quotes in the text are made safe). */
    public function default(mixed $value): self
    {
        unset($this->attributes['defaultRaw']);
        $this->attributes['default'] = $value;

        return $this;
    }

    /** Default value written as SQL (e.g. 'CURRENT_TIMESTAMP'). It goes in as it is: never use user input. */
    public function default_raw(string $expression): self
    {
        unset($this->attributes['default']);
        $this->attributes['defaultRaw'] = $expression;

        return $this;
    }

    /** The same as default_raw(). */
    public function defaultRaw(string $expression): self
    {
        return $this->default_raw($expression);
    }

    /** Number column that does not accept negative values (MySQL). */
    public function unsigned(bool $value = true): self
    {
        $this->attributes['unsigned'] = $value;

        return $this;
    }

    /** The database fills the column with the next number. */
    public function auto_increment(bool $value = true): self
    {
        $this->attributes['autoIncrement'] = $value;

        return $this;
    }

    /** The same as auto_increment(). */
    public function autoIncrement(bool $value = true): self
    {
        return $this->auto_increment($value);
    }

    /** Adds a unique index on the column. */
    public function unique(bool $value = true): self
    {
        $this->attributes['unique'] = $value;

        return $this;
    }

    /** Adds an index on the column. Pass a text to choose its name: ->index('orders_date'). */
    public function index(bool|string $value = true): self
    {
        $this->attributes['index'] = $value;

        return $this;
    }

    /** Marks the column as the primary key. */
    public function primary(bool $value = true): self
    {
        $this->attributes['primary'] = $value;

        return $this;
    }

    /** Column comment (only on MySQL and MariaDB; ignored on SQL Server and PostgreSQL). */
    public function comment(string $value): self
    {
        $this->attributes['comment'] = $value;

        return $this;
    }

    /**
     * Places the column after another. In schema::create() this works on every
     * database (it only reorders the columns); in schema::table(), only on MySQL.
     */
    public function after(string $column): self
    {
        unset($this->attributes['before'], $this->attributes['first']);
        $this->attributes['after'] = identifier::assert($column, 'coluna after');

        return $this;
    }

    /** Places the column before another (same rules as after()). */
    public function before(string $column): self
    {
        unset($this->attributes['after'], $this->attributes['first']);
        $this->attributes['before'] = identifier::assert($column, 'coluna before');

        return $this;
    }

    /** Places the column first in the table (same rules as after()). */
    public function first(): self
    {
        unset($this->attributes['after'], $this->attributes['before']);
        $this->attributes['first'] = true;

        return $this;
    }

    /** Uses the current date and time as the default. */
    public function use_current(): self
    {
        $this->attributes['useCurrent'] = true;

        return $this;
    }

    /** The same as use_current(). */
    public function useCurrent(): self
    {
        return $this->use_current();
    }

    /** Updates to the current date and time on every UPDATE (MySQL; SQL Server does not support this). */
    public function use_current_on_update(): self
    {
        $this->attributes['useCurrentOnUpdate'] = true;

        return $this;
    }

    /** The same as use_current_on_update(). */
    public function useCurrentOnUpdate(): self
    {
        return $this->use_current_on_update();
    }

    /** Alters an existing column instead of creating one (use in schema::table()). */
    public function change(): self
    {
        $this->change = true;

        return $this;
    }

    /**
     * Column calculated by the database and saved in the table: GENERATED ALWAYS AS (expr) STORED
     * on MySQL and PostgreSQL, AS (expr) PERSISTED on SQL Server. The expression is SQL and goes in as it is.
     */
    public function stored_as(string $expression): self
    {
        $this->attributes['storedAs'] = $expression;

        return $this;
    }

    /** The same as stored_as(). */
    public function storedAs(string $expression): self
    {
        return $this->stored_as($expression);
    }

    /**
     * Column calculated by the database each time it is read: GENERATED ALWAYS AS (expr) VIRTUAL on
     * MySQL, AS (expr) on SQL Server. The expression is SQL and goes in as it is.
     */
    public function virtual_as(string $expression): self
    {
        $this->attributes['virtualAs'] = $expression;

        return $this;
    }

    /** The same as virtual_as(). */
    public function virtualAs(string $expression): self
    {
        return $this->virtual_as($expression);
    }
}
