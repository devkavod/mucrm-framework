<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * One-to-many relation through another table: the parent reaches the rows of a third table
 * by passing through the middle one.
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
 * SQL when reading $department->time_entries:
 *   SELECT time_entries.* FROM time_entries
 *   INNER JOIN employees ON employees.id = time_entries.employee_id
 *   WHERE employees.department_id = ?
 *
 * with(), where_has, and with_count use the same join. If the middle
 * model uses soft delete, its deleted rows do not count.
 */
class has_many_through extends relation
{
    /** Middle table (employees). */
    protected string $throughTable;

    /** Column of the middle table that points to the parent (employees.department_id). */
    protected string $firstKey;

    /** Column of the last table that points to the middle one (time_entries.employee_id). */
    protected string $secondKey;

    /** Column of the middle table compared with $secondKey (employees.id). */
    protected string $secondLocalKey;

    /** Column that marks the middle row as deleted (soft delete), or null. */
    protected ?string $throughDeletedAt;

    protected bool $throughJoined = false;

    /**
     * @param builder $query          Query of the last model (time_entry).
     * @param model   $parent         Model that has the relation (department).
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

        $this->link_to_parent(fn () => $this->add_constraints());
    }

    /**
     * Adds the JOIN with the middle table, only once. Selects only the columns of the last table:
     * with SELECT *, the middle table's "id" would replace the record's "id".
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
     * Leaves out the rows whose middle row was deleted: a deleted employee does not bring its entries.
     */
    protected function add_through_conditions(builder $query): void
    {
        if ($this->throughDeletedAt !== null) {
            $query->where_null("{$this->throughTable}.{$this->throughDeletedAt}");
        }
    }

    /** Column of the middle table that points to the parent, with the table name in front. */
    public function get_qualified_foreign_key_name(): string
    {
        return "{$this->throughTable}.{$this->firstKey}";
    }

    /** Does the query read the parent's own table? The middle table may be the same one. */
    public function reads_parent_table(): bool
    {
        return parent::reads_parent_table()
            || strcasecmp($this->throughTable, $this->parent->get_table()) === 0;
    }

    /** Parent's key with the table name in front. */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /** Limits the query to the rows of this parent. */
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

    /** Limits the query to the rows of several parents at once (with()). */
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

    /** Column of the middle table that points to the parent. */
    public function get_eager_match_column(): string
    {
        return "{$this->throughTable}.{$this->firstKey}";
    }

    /** Value of the parent's key. */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->localKey);
    }

    /** Always true: this relation returns a list. */
    public function is_eager_many(): bool
    {
        return true;
    }

    /**
     * Query of the last table with the join and without the deleted middle rows (where_has, with_count).
     */
    public function get_relation_query(): builder
    {
        $query = $this->get_query();

        $this->add_through_conditions($query);

        return $query;
    }

    /** Returns the related records. */
    public function get()
    {
        return $this->query->get();
    }
}
