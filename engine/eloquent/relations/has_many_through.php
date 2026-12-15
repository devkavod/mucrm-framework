<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Has-many-through: the parent reaches rows in a third table by going
 * through a middle table.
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
 * Eager load, where_has, and with_count use the same join. If the middle
 * model uses soft delete, its deleted rows are left out.
 */
class has_many_through extends relation
{
    /** Middle table (employees). */
    protected string $throughTable;

    /** Key on the middle table that points at the parent (employees.department_id). */
    protected string $firstKey;

    /** Key on the far table that points at the middle one (time_entries.employee_id). */
    protected string $secondKey;

    /** Middle-table key compared with $secondKey (employees.id). */
    protected string $secondLocalKey;

    /** Soft-delete column of the middle model, or null. */
    protected ?string $throughDeletedAt;

    protected bool $throughJoined = false;

    /**
     * @param builder $query          Query for the far model.
     * @param model   $parent         Model that declares the relation (department).
     * @param model   $through        Middle model (employee).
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
     * JOIN the middle table once. Selects only the far table's columns:
     * with SELECT * the middle table's "id" would overwrite the record's.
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
     * Soft delete on the middle model: a deleted employee does not bring its entries.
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
     * Far-table query with the join and the middle model's soft delete (where_has, with_count).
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
