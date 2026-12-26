<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * One-to-many relation: the foreign key is in the other table.
 * Example: a post has many comments (comments.post_id).
 */
class has_many extends relation
{
    /**
     * Prepares the query of the related rows. When the parent already has its key,
     * the query looks only for its rows.
     *
     * @param builder $query Query of the related table (comments).
     * @param model $parent Model that has the relation (post).
     * @param string $foreignKey Column of the related table that points to the parent (post_id).
     * @param string $localKey Key of the parent (id).
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        // A parent without a key (a model not saved yet, for example): no rows. Without this,
        // the query would have no WHERE and would return the whole table.
        $this->link_to_parent(function (): void {
            if ($this->parent->get_attribute($this->localKey) !== null) {
                $this->add_constraints();
            } else {
                $this->constrain_to_nothing();
            }
        });
    }

    /**
     * Foreign key with the table name in front.
     *
     * @return string Example: 'comments.post_id'
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Parent's key with the table name in front.
     *
     * @return string Example: 'posts.id'
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Limits the query to the rows of this parent.
     *
     * WHERE foreign key = parent's key.
     * If the parent has no key (a model not saved yet, for example),
     * no row is returned.
     */
    public function add_constraints(): void
    {
        $value = $this->parent->{$this->localKey} ?? null;

        if ($value !== null) {
            $this->query->where($this->foreignKey, '=', $value);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Limits the query to the rows of several parents at once (with()).
     *
     * Takes the keys of the parents and searches the rows of all of them
     * with one WHERE IN, instead of one query per parent.
     *
     * @param array<int, model> $models The parents.
     */
    public function add_eager_constraints(array $models): void
    {
        $keys = $this->get_eager_keys($models);

        if (empty($keys)) {
            $this->constrain_to_nothing();

            return;
        }

        $this->query->where_in($this->get_eager_match_column(), $keys);
    }

    /**
     * Foreign key of the related table (table.foreign_key).
     */
    public function get_eager_match_column(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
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
     * Returns the related records.
     *
     * @return array<int, model>
     */
    public function get()
    {
        return $this->query->get();
    }

    /**
     * Creates a related record, already with the foreign key.
     *
     * It is created with model::create(), so its events and
     * automatic UUID work as usual.
     *
     * @param array $attributes Values of the new record.
     * @return model The record that was created.
     */
    public function create(array $attributes)
    {
        return $this->create_related($attributes, [$this->foreignKey => $this->parent->{$this->localKey}]);
    }

    /**
     * Updates all the related records at once.
     *
     * Example: `$post->comments()->update(['active' => 0]);`
     *
     * @param array $attributes Column => new value.
     * @return bool
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Deletes all the related records.
     *
     * Example: `$post->comments()->delete();`
     *
     * @return bool
     */
    public function delete()
    {
        return $this->query->destroy();
    }
}
