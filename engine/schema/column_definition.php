<?php

namespace MUCRM\engine\schema;

/**
 * Coluna de um blueprint. Os modificadores podem ser encadeados:
 *
 *   $table->string('email', 150)->nullable()->unique();
 *   $table->integer('level')->default(1)->after('name');
 */
class column_definition
{
    public string $name;

    public string $type;

    /** @var array<string, mixed> */
    public array $attributes = [];

    public bool $change = false;

    /**
     * @param string               $name       Nome da coluna.
     * @param string               $type       Tipo lógico (string, integer, uuid…).
     * @param array<string, mixed> $attributes Modificadores iniciais.
     */
    public function __construct(string $name, string $type, array $attributes = [])
    {
        $this->name       = identifier::assert($name, 'coluna');
        $this->type       = $type;
        $this->attributes = $attributes;
    }

    /** Permite NULL na coluna. */
    public function nullable(bool $value = true): self
    {
        $this->attributes['nullable'] = $value;

        return $this;
    }

    /** Valor padrão: null, booleano, número ou texto (texto é escapado). */
    public function default(mixed $value): self
    {
        unset($this->attributes['defaultRaw']);
        $this->attributes['default'] = $value;

        return $this;
    }

    /** Valor padrão como expressão SQL, sem escape (ex.: 'CURRENT_TIMESTAMP'). */
    public function default_raw(string $expression): self
    {
        unset($this->attributes['default']);
        $this->attributes['defaultRaw'] = $expression;

        return $this;
    }

    /** Alias de default_raw(). */
    public function defaultRaw(string $expression): self
    {
        return $this->default_raw($expression);
    }

    /** Coluna numérica sem sinal (MySQL). */
    public function unsigned(bool $value = true): self
    {
        $this->attributes['unsigned'] = $value;

        return $this;
    }

    /** Coluna autoincremento. */
    public function auto_increment(bool $value = true): self
    {
        $this->attributes['autoIncrement'] = $value;

        return $this;
    }

    /** Alias de auto_increment(). */
    public function autoIncrement(bool $value = true): self
    {
        return $this->auto_increment($value);
    }

    /** Cria um índice único para a coluna. */
    public function unique(bool $value = true): self
    {
        $this->attributes['unique'] = $value;

        return $this;
    }

    /** Cria um índice para a coluna. */
    public function index(bool|string $value = true): self
    {
        $this->attributes['index'] = $value;

        return $this;
    }

    /** Define a coluna como chave primária. */
    public function primary(bool $value = true): self
    {
        $this->attributes['primary'] = $value;

        return $this;
    }

    /** Comentário da coluna (MySQL; ignorado no SQL Server). */
    public function comment(string $value): self
    {
        $this->attributes['comment'] = $value;

        return $this;
    }

    /**
     * Posiciona a coluna depois de outra. Em schema::create() funciona em qualquer banco
     * (só reordena as colunas); em schema::table(), apenas no MySQL.
     */
    public function after(string $column): self
    {
        unset($this->attributes['before'], $this->attributes['first']);
        $this->attributes['after'] = identifier::assert($column, 'coluna after');

        return $this;
    }

    /** Posiciona a coluna antes de outra (mesmas regras de after()). */
    public function before(string $column): self
    {
        unset($this->attributes['after'], $this->attributes['first']);
        $this->attributes['before'] = identifier::assert($column, 'coluna before');

        return $this;
    }

    /** Posiciona a coluna como a primeira da tabela (mesmas regras de after()). */
    public function first(): self
    {
        unset($this->attributes['after'], $this->attributes['before']);
        $this->attributes['first'] = true;

        return $this;
    }

    /** Usa a data e hora atual como valor padrão. */
    public function use_current(): self
    {
        $this->attributes['useCurrent'] = true;

        return $this;
    }

    /** Alias de use_current(). */
    public function useCurrent(): self
    {
        return $this->use_current();
    }

    /** Atualiza com a data e hora atual a cada UPDATE (MySQL; o SQL Server não suporta). */
    public function use_current_on_update(): self
    {
        $this->attributes['useCurrentOnUpdate'] = true;

        return $this;
    }

    /** Alias de use_current_on_update(). */
    public function useCurrentOnUpdate(): self
    {
        return $this->use_current_on_update();
    }

    /** Altera uma coluna existente em vez de criar (use em schema::table()). */
    public function change(): self
    {
        $this->change = true;

        return $this;
    }

    /**
     * Coluna calculada armazenada: GENERATED ALWAYS AS (expr) STORED no MySQL e
     * AS (expr) PERSISTED no SQL Server. A expressão é SQL puro, sem escape.
     */
    public function stored_as(string $expression): self
    {
        $this->attributes['storedAs'] = $expression;

        return $this;
    }

    /** Alias de stored_as(). */
    public function storedAs(string $expression): self
    {
        return $this->stored_as($expression);
    }

    /**
     * Coluna calculada virtual: GENERATED ALWAYS AS (expr) VIRTUAL no MySQL e
     * AS (expr) no SQL Server. A expressão é SQL puro, sem escape.
     */
    public function virtual_as(string $expression): self
    {
        $this->attributes['virtualAs'] = $expression;

        return $this;
    }

    /** Alias de virtual_as(). */
    public function virtualAs(string $expression): self
    {
        return $this->virtual_as($expression);
    }
}
