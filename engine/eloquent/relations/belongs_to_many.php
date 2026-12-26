<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Many-to-many relation, through a pivot table (a middle table with the keys of both sides).
 *
 * Example: a post has many categories, and a category has many posts. The
 * category_post table has post_id and category_id.
 */
class belongs_to_many extends relation
{
    /**
     * Name of the pivot table.
     */
    protected string $pivotTable;

    /**
     * Column of the pivot that points to this model.
     */
    protected string $foreignPivotKey;

    /**
     * Column of the pivot that points to the related model.
     */
    protected string $relatedPivotKey;

    /**
     * Primary key of the related model.
     */
    protected string $relatedKey;

    /**
     * true after the JOIN with the pivot was added to the query.
     */
    protected bool $pivotJoined = false;

    /**
     * Prepares the query of the related rows.
     *
     * It already includes the JOIN with the pivot table.
     *
     * @param builder $query Query of the related table.
     * @param model $parent Model that has the relation.
     * @param string $table Name of the pivot table.
     * @param string $foreignPivotKey Column of the pivot that points to $parent.
     * @param string $relatedPivotKey Column of the pivot that points to the related model.
     * @param string $localKey Primary key of $parent.
     * @param string $relatedKey Primary key of the related model.
     */
    public function __construct(builder $query, model $parent, string $table, string $foreignPivotKey, string $relatedPivotKey, string $localKey, string $relatedKey)
    {
        $this->pivotTable      = $table;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->relatedPivotKey = $relatedPivotKey;
        $this->relatedKey      = $relatedKey;

        // Keep the values in the base class
        parent::__construct($query, $parent, $relatedPivotKey, $localKey);

        // Add the JOIN with the pivot (only once; with(), where_has and with_count use the same one).
        // Select only the columns of the related table: with SELECT *, the pivot's "id"
        // would replace the related row's "id".
        $this->ensure_pivot_join();

        // If the parent has its key (a saved model), look only for its rows; if not, return none.
        // The key read here is the parent's own (id, for example), never the pivot's column.
        $this->link_to_parent(function (): void {
            if (isset($this->parent->{$this->localKey})) {
                $this->add_constraints();
            } else {
                $this->constrain_to_nothing();
            }
        });
    }

    /**
     * Adds the JOIN with the pivot (only once) and selects the columns of the related table.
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
     * Column of the pivot that points to the parent, with the table name in front.
     *
     * @return string E.g. 'post_tag.post_id'
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->pivotTable . '.' . $this->foreignPivotKey;
    }

    /**
     * Key of the parent model, with the table name in front.
     *
     * Used by where_has() and where_doesnt_have() to link the subquery to the main query:
     * pivot column = parent's
     * key.
     *
     * @return string E.g. 'posts.id'
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Limits the query to the rows linked to this parent.
     *
     * Uses the JOIN with the pivot and keeps only the rows whose pivot
     * column has the parent's key.
     */
    public function add_constraints(): void
    {
        // JOIN with the pivot (added only once)
        $this->ensure_pivot_join();

        $parentKey = $this->parent->{$this->localKey} ?? null;

        if ($parentKey !== null) {
            $this->query->where("{$this->pivotTable}.{$this->foreignPivotKey}", '=', $parentKey);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Limits the query to the rows linked to several parents at once (with()).
     *
     * Uses the same JOIN and a WHERE IN on the pivot column with the keys of
     * all the parents. The database says which parent each row
     * belongs to (see builder::select_eager_matches()).
     *
     * @param array<int, model> $models The parents.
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
     * Column of the pivot that points to the parent.
     */
    public function get_eager_match_column(): string
    {
        return "{$this->pivotTable}.{$this->foreignPivotKey}";
    }

    /**
     * Value of the parent's key.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->localKey);
    }

    /**
     * Always true: this relation returns a list.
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
     * Returns the related models.
     *
     * @return array<int, model>
     */
    public function get()
    {
        return $this->query->get();
    }

    /**
     * Returns a query of the pivot table alone.
     *
     * The base model class is used, with the pivot as its table.
     *
     * @return builder
     */
    protected function new_pivot_query()
    {
        $parentClass = get_class($this->parent);

        return $parentClass::query()->table($this->pivotTable);
    }

    /**
     * Also reads these columns of the pivot. They are in $related->pivot, together with the two keys:
     *
     *   return $this->belongs_to_many(product::class)->with_pivot('quantity', 'price');
     *   $order->products->first()->pivot->quantity;
     *
     * Call it after select(): a select() called later replaces the columns and removes these.
     */
    public function with_pivot(string|array ...$columns): static
    {
        $names = [$this->foreignPivotKey, $this->relatedPivotKey];

        foreach ($columns as $column) {
            array_push($names, ...array_values((array) $column));
        }

        $this->query->select_pivot($this->pivotTable, array_unique($names));

        return $this;
    }

    /**
     * Creates the related record and links it to this one. If one of the two fails, nothing is saved.
     *
     *   $order->products()->create(['name' => 'Desk'], ['quantity' => 2]);
     *
     * @param array $attributes Values of the new record.
     * @param array $pivot Other columns to write in the pivot row.
     * @return model The record that was created.
     */
    public function create(array $attributes, array $pivot = [])
    {
        return $this->query->run_in_transaction(function () use ($attributes, $pivot) {
            $related = $this->create_related($attributes, []);
            $this->attach($related->{$this->relatedKey}, $pivot);

            return $related;
        });
    }

    /**
     * Links one or more records to this one.
     *
     * Inserts rows in the pivot table. The links that
     * already exist are not removed.
     *
     *   $order->products()->attach(5, ['quantity' => 2]);
     *   $order->products()->attach([5 => ['quantity' => 2], 8 => ['quantity' => 1]]);
     *
     * @param mixed $id One ID, a list of IDs, or an array of ID => pivot columns.
     * @param array $attributes Other columns to write in all the pivot rows.
     */
    public function attach($id, array $attributes = []): void
    {
        $records = $this->pivot_records(is_array($id) ? $id : [$id]);

        if (count($records) > 1) {
            $this->query->run_in_transaction(fn () => $this->insert_pivot_records($records, $attributes));
        } else {
            $this->insert_pivot_records($records, $attributes);
        }
    }

    /**
     * Removes the link with one or more records (the records are not deleted).
     *
     * Without IDs, removes all the links of this record.
     *
     * @param mixed|null $ids IDs to unlink, or null for all of them.
     * @return bool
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
     * Changes the other columns of a link that already exists.
     *
     *   $order->products()->update_existing_pivot(5, ['quantity' => 3]);
     *
     * @param mixed $id Related ID.
     * @param array $attributes Pivot column => new value.
     * @return bool
     */
    public function update_existing_pivot($id, array $attributes): bool
    {
        return $this->new_pivot_query()
            ->where($this->foreignPivotKey, $this->parent->{$this->localKey})
            ->where($this->relatedPivotKey, $id)
            ->update($attributes);
    }

    /**
     * Makes the links be exactly the ones in the list.
     *
     * The links that are not in the list are removed, and the missing
     * ones are created.
     * If there is an error, nothing changes.
     *
     *   $order->products()->sync([5, 8]);
     *   $order->products()->sync([5 => ['quantity' => 2], 8]);   // also updates the columns given
     *
     * @param array $ids IDs that must be linked, or ID => pivot columns.
     * @return array IDs in 'attached' (created), 'detached' (removed), and 'updated' (columns changed).
     */
    public function sync(array $ids): array
    {
        $wanted  = $this->index_by_key($this->pivot_records($ids));
        $current = $this->linked_ids();

        $attach = array_diff_key($wanted, $current);
        $detach = array_diff_key($current, $wanted);
        $update = array_filter(array_intersect_key($wanted, $current), static fn (array $record): bool => $record[1] !== []);

        return $this->write_links($attach, $detach, $update);
    }

    /**
     * Inverts the links: removes the ones that exist and creates the ones that do not.
     *
     * Useful for an on/off button, like marking a
     * product as a favorite.
     *
     * @param array $ids IDs to invert, or ID => pivot columns.
     * @return array IDs in 'attached' (created) and 'detached' (removed).
     */
    public function toggle(array $ids): array
    {
        $wanted  = $this->index_by_key($this->pivot_records($ids));
        $current = $this->linked_ids(array_column($wanted, 0));

        return $this->write_links(array_diff_key($wanted, $current), array_intersect_key($current, $wanted), []);
    }

    /**
     * Writes the changes of sync() and toggle() in one transaction: all of them or none.
     *
     * @param array<string, array{0: mixed, 1: array}> $attach
     * @param array<string, mixed>                     $detach
     * @param array<string, array{0: mixed, 1: array}> $update
     */
    private function write_links(array $attach, array $detach, array $update): array
    {
        if ($attach !== [] || $detach !== [] || $update !== []) {
            $this->query->run_in_transaction(function () use ($attach, $detach, $update): void {
                if ($detach !== []) {
                    $this->detach(array_values($detach));
                }

                $this->insert_pivot_records($attach);

                foreach ($update as [$id, $attributes]) {
                    $this->update_existing_pivot($id, $attributes);
                }
            });
        }

        return [
            'attached' => array_column($attach, 0),
            'detached' => array_values($detach),
            'updated'  => array_column($update, 0),
        ];
    }

    /**
     * Turns [5, 8 => ['quantity' => 2]] into [[5, []], [8, ['quantity' => 2]]].
     *
     * @return list<array{0: mixed, 1: array}>
     */
    private function pivot_records(array $ids): array
    {
        $records = [];

        foreach ($ids as $key => $value) {
            $records[] = is_array($value) ? [$key, $value] : [$value, []];
        }

        return $records;
    }

    private function insert_pivot_records(array $records, array $attributes = []): void
    {
        foreach ($records as [$relatedId, $columns]) {
            $this->new_pivot_query()->insert(array_merge($attributes, $columns, [
                $this->foreignPivotKey => $this->parent->{$this->localKey},
                $this->relatedPivotKey => $relatedId,
            ]));
        }
    }

    /**
     * One record per ID: if an ID repeats, the last one stays.
     */
    private function index_by_key(array $records): array
    {
        $indexed = [];

        foreach ($records as $record) {
            $indexed[self::comparable_key($record[0])] = $record;
        }

        return $indexed;
    }

    /**
     * IDs already linked to the parent, by the key of comparable_key().
     *
     * @param array|null $only Look only for these IDs.
     * @return array<string, mixed>
     */
    private function linked_ids(?array $only = null): array
    {
        $query = $this->new_pivot_query()
            ->select($this->relatedPivotKey)
            ->where($this->foreignPivotKey, $this->parent->{$this->localKey});

        if ($only !== null) {
            $query->where_in($this->relatedPivotKey, $only);
        }

        $ids = [];

        foreach ($this->current_pivot_ids($query->get()) as $id) {
            $ids[self::comparable_key($id)] = $id;
        }

        return $ids;
    }

    /**
     * Text used to compare two IDs. SQL Server returns a UUID in upper case, and the application creates it in lower case.
     */
    private static function comparable_key(mixed $id): string
    {
        $id = (string) $id;

        // With this prefix, PHP does not turn a numeric key into an integer.
        return 'k:' . (\MUCRM\engine\support\str::is_uuid($id) ? strtolower($id) : $id);
    }

    /**
     * IDs of the related records in these pivot rows.
     *
     * Reads the attribute directly, so a column is not confused with a
     * method of the model that has the same name.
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
