<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Relação "tem muitos através de": o pai alcança registros de uma terceira
 * tabela passando por uma tabela do meio.
 *
 *   department (id) → employees (department_id, id) → time_entries (employee_id)
 *
 *   class department extends model
 *   {
 *       public function time_entries()
 *       {
 *           return $this->has_many_through(time_entry::class, employee::class);
 *       }
 *   }
 *
 * SQL (lazy):
 *   SELECT time_entries.* FROM time_entries
 *   INNER JOIN employees ON employees.id = time_entries.employee_id
 *   WHERE employees.department_id = ?
 *
 * Eager load, where_has e with_count usam a mesma junção. Se o model do meio
 * tem soft delete, os registros excluídos dele ficam de fora.
 */
class has_many_through extends relation
{
    /** Tabela do meio (employees). */
    protected string $throughTable;

    /** Chave na tabela do meio que aponta para o pai (employees.department_id). */
    protected string $firstKey;

    /** Chave na tabela final que aponta para a do meio (time_entries.employee_id). */
    protected string $secondKey;

    /** Chave da tabela do meio comparada com $secondKey (employees.id). */
    protected string $secondLocalKey;

    /** Coluna de soft delete do model do meio, ou null. */
    protected ?string $throughDeletedAt;

    protected bool $throughJoined = false;

    /**
     * @param builder $query          Consulta do model final.
     * @param model   $parent         Model que declara a relação (department).
     * @param model   $through        Model do meio (employee).
     * @param string  $firstKey       employees.department_id
     * @param string  $secondKey      time_entries.employee_id
     * @param string  $localKey       departments.id
     * @param string  $secondLocalKey employees.id
     */
    public function __construct(builder $query, model $parent, model $through, string $firstKey, string $secondKey, string $localKey, string $secondLocalKey)
    {
        $this->throughTable     = $through->get_table();
        $this->firstKey         = $firstKey;
        $this->secondKey        = $secondKey;
        $this->secondLocalKey   = $secondLocalKey;
        $this->throughDeletedAt = method_exists($through, 'get_deleted_at_column') ? $through->get_deleted_at_column() : null;

        parent::__construct($query, $parent, $firstKey, $localKey);

        $this->ensure_through_join();

        if ($this->parent->get_attribute($this->localKey) !== null) {
            $this->add_constraints();
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * JOIN com a tabela do meio (uma vez). Seleciona só as colunas da tabela
     * final: com SELECT * o "id" da tabela do meio sobrescreveria o do registro.
     */
    protected function ensure_through_join(): void
    {
        if ($this->throughJoined) {
            return;
        }

        $table = $this->query->get_table();

        $this->query->join(
            $this->throughTable,
            "{$this->throughTable}.{$this->secondLocalKey}",
            '=',
            "{$table}.{$this->secondKey}"
        );

        if ($this->query->get_columns() === ['*']) {
            $this->query->select("{$table}.*");
        }

        $this->throughJoined = true;
    }

    /**
     * Soft delete do model do meio: funcionário excluído não traz os lançamentos.
     */
    protected function add_through_conditions(builder $query): void
    {
        if ($this->throughDeletedAt !== null) {
            $query->where_null("{$this->throughTable}.{$this->throughDeletedAt}");
        }
    }

    public function get_qualified_foreign_key_name(): string
    {
        return "{$this->throughTable}.{$this->firstKey}";
    }

    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    public function add_constraints(): void
    {
        $this->ensure_through_join();

        $value = $this->parent->get_attribute($this->localKey);

        if ($value === null) {
            $this->constrain_to_nothing();

            return;
        }

        $this->query->where("{$this->throughTable}.{$this->firstKey}", '=', $value);
        $this->add_through_conditions($this->query);
    }

    public function add_eager_constraints(array $models): void
    {
        $this->ensure_through_join();

        $keys = $this->get_eager_keys($models);

        if (empty($keys)) {
            $this->constrain_to_nothing();

            return;
        }

        $this->query->where_in($this->get_eager_match_column(), $keys);
        $this->add_through_conditions($this->query);
    }

    public function get_eager_match_column(): string
    {
        return "{$this->throughTable}.{$this->firstKey}";
    }

    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->localKey);
    }

    public function is_eager_many(): bool
    {
        return true;
    }

    /**
     * Consulta da tabela final com a junção e o soft delete do meio (where_has, with_count).
     */
    public function get_relation_query(): builder
    {
        $query = $this->get_query();

        $this->add_through_conditions($query);

        return $query;
    }

    public function get()
    {
        return $this->query->get();
    }
}
