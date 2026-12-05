<?php

namespace MUCRM\engine\schema;

class column_definition
{
    public string $name;

    public string $type;

    /** @var array<string, mixed> */
    public array $attributes = [];

    public bool $change = false;

    public function __construct(string $name, string $type, array $attributes = [])
    {
        $this->name       = identifier::assert($name, 'coluna');
        $this->type       = $type;
        $this->attributes = $attributes;
    }

    public function nullable(bool $value = true): self
    {
        $this->attributes['nullable'] = $value;

        return $this;
    }

    public function default(mixed $value): self
    {
        unset($this->attributes['defaultRaw']);
        $this->attributes['default'] = $value;

        return $this;
    }

    public function default_raw(string $expression): self
    {
        unset($this->attributes['default']);
        $this->attributes['defaultRaw'] = $expression;

        return $this;
    }

    public function defaultRaw(string $expression): self
    {
        return $this->default_raw($expression);
    }

    public function unsigned(bool $value = true): self
    {
        $this->attributes['unsigned'] = $value;

        return $this;
    }

    public function auto_increment(bool $value = true): self
    {
        $this->attributes['autoIncrement'] = $value;

        return $this;
    }

    public function autoIncrement(bool $value = true): self
    {
        return $this->auto_increment($value);
    }

    public function unique(bool $value = true): self
    {
        $this->attributes['unique'] = $value;

        return $this;
    }

    public function index(bool|string $value = true): self
    {
        $this->attributes['index'] = $value;

        return $this;
    }

    public function primary(bool $value = true): self
    {
        $this->attributes['primary'] = $value;

        return $this;
    }

    public function comment(string $value): self
    {
        $this->attributes['comment'] = $value;

        return $this;
    }

    public function after(string $column): self
    {
        unset($this->attributes['before'], $this->attributes['first']);
        $this->attributes['after'] = identifier::assert($column, 'coluna after');

        return $this;
    }

    public function before(string $column): self
    {
        unset($this->attributes['after'], $this->attributes['first']);
        $this->attributes['before'] = identifier::assert($column, 'coluna before');

        return $this;
    }

    public function first(): self
    {
        unset($this->attributes['after'], $this->attributes['before']);
        $this->attributes['first'] = true;

        return $this;
    }

    public function use_current(): self
    {
        $this->attributes['useCurrent'] = true;

        return $this;
    }

    public function useCurrent(): self
    {
        return $this->use_current();
    }

    public function use_current_on_update(): self
    {
        $this->attributes['useCurrentOnUpdate'] = true;

        return $this;
    }

    public function useCurrentOnUpdate(): self
    {
        return $this->use_current_on_update();
    }

    public function change(): self
    {
        $this->change = true;

        return $this;
    }

    public function stored_as(string $expression): self
    {
        $this->attributes['storedAs'] = $expression;

        return $this;
    }

    public function storedAs(string $expression): self
    {
        return $this->stored_as($expression);
    }

    public function virtual_as(string $expression): self
    {
        $this->attributes['virtualAs'] = $expression;

        return $this;
    }

    public function virtualAs(string $expression): self
    {
        return $this->virtual_as($expression);
    }
}
