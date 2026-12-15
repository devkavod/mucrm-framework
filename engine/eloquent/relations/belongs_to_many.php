<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * class belongs_to_many
 *
 * A many-to-many database relation through a pivot table.
 * A category belongs to many posts, and the other way around.
 */
class belongs_to_many extends relation
{
    /**
     * Intermediate / pivot table name.
     */
    protected string $pivotTable;

    /**
     * Pivot column that points at the parent model.
     */
    protected string $foreignPivotKey;

    /**
     * Pivot column that points at the related model.
     */
    protected string $relatedPivotKey;

    /**
     * Primary key name on the related model.
     */
    protected string $relatedKey;

    /**
     * Whether the JOIN to the pivot has already been applied to the query.
     */
    protected bool $pivotJoined = false;

    /**
     * Many-to-many relation constructor.
     *
     * Sets up the pivot table and calls the parent constructor.
     *
     * @param builder $query Builder for the related (target) table.
     * @param model $parent Parent model that defines the relation.
     * @param string $table Pivot (intermediate) table name.
     * @param string $foreignPivotKey Parent model's foreign key column on the pivot.
     * @param string $relatedPivotKey Related model's foreign key column on the pivot.
     * @param string $localKey Parent model's primary key column.
     * @param string $relatedKey Target model's primary key column.
     */
    public function __construct(builder $query, model $parent, string $table, string $foreignPivotKey, string $relatedPivotKey, string $localKey, string $relatedKey)
    {
        $this->pivotTable      = $table;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->relatedPivotKey = $relatedPivotKey;
        $this->relatedKey      = $relatedKey;

        // Hand off to the base relation
        parent::__construct($query, $parent, $relatedPivotKey, $localKey);

        // JOIN the pivot once (lazy, eager, where_has, and with_count reuse it).
        // Select only the related model's columns: with SELECT * the pivot's "id"
        // would overwrite the related row's "id".
        $this->ensure_pivot_join();

        // O SEGREDO: Verificamos se o pai tem a LOCAL KEY (ex: id ou employee_code)
        // Se tentarmos acessar a foreignPivotKey no pai, daria erro de Lazy Loading.
        if (isset($this->parent->{$this->localKey})) {
            $this->add_constraints();
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Ensures the INNER JOIN to the pivot (without duplicating it) and the SELECT of the related table.
     */
    protected function ensure_pivot_join(): void
    {
        if ($this->pivotJoined) {
            return;
        }

        $table = $this->query->get_table();

        $this->query->join(
            $this->pivotTable,
            "{$table}.{$this->relatedKey}",
            "=",
            "{$this->pivotTable}.{$this->relatedPivotKey}"
        );

        if ($this->query->get_columns() === ['*']) {
            $this->query->select("{$table}.*");
        }

        $this->pivotJoined = true;
    }

    /**
     * Returns the parent foreign key, qualified by the pivot table.
     *
     * @return string The qualified key name (e.g. 'post_tag.post_id').
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->pivotTable . '.' . $this->foreignPivotKey;
    }

    /**
     * Returns the parent model's local key, qualified.
     *
     * Used by where_has()/where_doesnt_have(): the subquery (related JOIN pivot)
     * is correlated by pivot.foreignPivotKey = parent.localKey.
     * (It used to return related.relatedKey, which compared the pivot with itself.)
     *
     * @return string The qualified key name (e.g. 'posts.id').
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Sets the main SQL constraint for walking the relation directly.
     *
     * Runs the dynamic INNER JOIN on the declared pivot and keeps the
     * rows whose pivot key matches the current parent model's primary id.
     */
    public function add_constraints(): void
    {
        // JOIN between the target table and the pivot (applied once)
        $this->ensure_pivot_join();

        $parentKey = $this->parent->{$this->localKey} ?? null;

        if ($parentKey !== null) {
            $this->query->where("{$this->pivotTable}.{$this->foreignPivotKey}", '=', $parentKey);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Constraints used only for eager loading.
     *
     * Reuses the JOIN already applied and, instead of binding a single parent ID,
     * adds a WHERE IN on the pivot column. Matching each parent is done
     * by the database itself (see builder::select_eager_matches()).
     *
     * @param array<int, model> $models Loaded instances of the parent model.
     */
    public function add_eager_constraints(array $models): void
    {
        $this->ensure_pivot_join();

        $keys = $this->get_eager_keys($models);

        if (empty($keys)) {
            $this->constrain_to_nothing();

            return;
        }

        $this->query->where_in($this->get_eager_match_column(), $keys);
    }

    /**
     * Pivot column that points at the parent model.
     */
    public function get_eager_match_column(): string
    {
        return "{$this->pivotTable}.{$this->foreignPivotKey}";
    }

    /**
     * The parent model's local key value.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->localKey);
    }

    /**
     * Always true: the relation returns a collection.
     */
    public function is_eager_many(): bool
    {
        return true;
    }

    /**
     * with_count() counts the links in the pivot table.
     */
    public function get_count_table(): string
    {
        return $this->pivotTable;
    }

    /**
     * Runs this builder's final query and returns every matching model.
     *
     * @return array<int, model> Target-table rows materialized as models.
     */
    public function get()
    {
        return $this->query->get();
    }

    /**
     * Builds a query builder aimed only at the pivot table.
     *
     * The pivot's model class is the root class, with its table swapped at runtime.
     *
     * @return builder
     */
    protected function new_pivot_query()
    {
        $parentClass = get_class($this->parent);

        return $parentClass::query()->table($this->pivotTable);
    }

    /**
     * Attaches one or more IDs, linking the parent to the target entities.
     *
     * Inserts rows into the pivot without destroying or removing
     * links that already exist.
     *
     * @param mixed $id A single target ID, or an array of IDs.
     * @param array $attributes Optional extra column values for the pivot row.
     */
    public function attach($id, array $attributes = []): void
    {
        $parentId = $this->parent->{$this->localKey};
        $ids      = is_array($id) ? $id : [$id];

        foreach ($ids as $relatedId) {
            $record = array_merge($attributes, [
                $this->foreignPivotKey => $parentId,
                $this->relatedPivotKey => $relatedId,
            ]);

            $this->new_pivot_query()->insert($record);
        }
    }

    /**
     * Detaches one or more IDs, dropping links from the pivot.
     *
     * With no IDs, it clears every pivot link for this $parentId.
     *
     * @param mixed|null $ids IDs to remove, or null to clear them all.
     * @return bool Whether the delete statement succeeded.
     */
    public function detach($ids = null): bool
    {
        $parentId = $this->parent->{$this->localKey};
        $query    = $this->new_pivot_query()->where($this->foreignPivotKey, $parentId);

        if (!is_null($ids)) {
            $ids = is_array($ids) ? $ids : (array) $ids;
            $query->where_in($this->relatedPivotKey, $ids);
        }

        return $query->destroy();
    }

    /**
     * Syncs a given list of IDs onto the parent.
     *
     * After it runs, the pivot matches that list exactly:
     * keys that were not given are removed, and missing keys are added.
     *
     * @param array $ids The IDs that should be linked to the parent.
     * @return array Map with 'attached' (inserted) and 'detached' (removed).
     */
    public function sync(array $ids): array
    {
        $parentId = $this->parent->{$this->localKey};

        $currentIds = $this->current_pivot_ids(
            $this->new_pivot_query()
                ->select($this->relatedPivotKey)
                ->where($this->foreignPivotKey, $parentId)
                ->get()
        );

        $detachIds = array_diff($currentIds, $ids);
        $attachIds = array_diff($ids, $currentIds);

        if (!empty($detachIds)) {
            $this->detach($detachIds);
        }

        if (!empty($attachIds)) {
            $this->attach($attachIds);
        }

        return ['attached' => array_values($attachIds), 'detached' => array_values($detachIds)];
    }

    /**
     * Toggles pivot links: detaches what is there, attaches what is missing.
     *
     * Detaches a link when the pivot row exists, or attaches it
     * when the row is absent.
     *
     * @param array $ids IDs to check and flip on the pivot.
     * @return array What was detached and attached.
     */
    public function toggle(array $ids): array
    {
        $parentId = $this->parent->{$this->localKey};

        $currentIds = $this->current_pivot_ids(
            $this->new_pivot_query()
                ->select($this->relatedPivotKey)
                ->where($this->foreignPivotKey, $parentId)
                ->where_in($this->relatedPivotKey, $ids)
                ->get()
        );

        $detachIds = $currentIds;
        $attachIds = array_diff($ids, $currentIds);

        if (!empty($detachIds)) {
            $this->detach($detachIds);
        }

        if (!empty($attachIds)) {
            $this->attach($attachIds);
        }

        return ['attached' => array_values($attachIds), 'detached' => array_values($detachIds)];
    }

    /**
     * Related IDs from the pivot rows.
     *
     * get() returns a collection (ArrayObject) — array_map() on it threw a TypeError.
     * Reads the raw attribute so the column is not confused with a method on the parent model.
     *
     * @param iterable $records
     * @return array
     */
    protected function current_pivot_ids(iterable $records): array
    {
        $ids = [];

        foreach ($records as $record) {
            $ids[] = $record instanceof model
                ? ($record->get_attributes()[$this->relatedPivotKey] ?? null)
                : ($record->{$this->relatedPivotKey} ?? null);
        }

        return $ids;
    }
}
