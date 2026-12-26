<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * The other side of has_one and has_many: the foreign key is in this model's table.
 * Example: a comment belongs to a post (comments.post_id).
 */
class belongs_to extends relation
{
    /**
     * Prepares the query of the owner. When the model already has the foreign key filled in,
     * the query looks only for that owner.
     *
     * @param builder $query Query of the owner's table (posts).
     * @param model $parent Model that has the foreign key (comment).
     * @param string $foreignKey Foreign key column (post_id).
     * @param string $localKey Primary key of the owner (id).
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);


        // With a null foreign key, no row is returned (see add_constraints()). Without this, the query
        // would have no WHERE and would return the first row of the table.
        $this->link_to_parent(fn () => $this->add_constraints());
    }

    /**
     * Foreign key with the table name in front.
     *
     * @return string Example: 'comments.post_id'
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Owner's key with the table name in front.
     *
     * @return string Example: 'posts.id'
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->localKey;
    }

    /** Column of this model used by where_has(): the foreign key. */
    public function get_qualified_parent_column(): string
    {
        return $this->get_qualified_foreign_key_name();
    }

    /**
     * Limits the query to the owner of this model.
     *
     * WHERE owner's key = this model's foreign key. If the foreign key is
     * null, no row is returned.
     */
    public function add_constraints(): void
    {
        $foreignKeyValue = $this->parent->get_attribute($this->foreignKey);

        if ($foreignKeyValue !== null) {
            $this->query->where($this->localKey, '=', $foreignKeyValue);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Limits the query to the owners of several models at once (with()).
     *
     * Takes the different foreign keys and searches all the owners with one WHERE IN.
     *
     * @param array<int, model> $models Models that will receive their owner.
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
     * Column of the owner's table compared with the foreign key.
     */
    public function get_eager_match_column(): string
    {
        return $this->query->get_table() . '.' . $this->localKey;
    }

    /**
     * Value of the foreign key in this model.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->foreignKey);
    }

    /**
     * Returns the owner, or null when there is none.
     *
     * There is at most one, so this returns the first row.
     *
     * @return model|null
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Creates the owner and links it to this model.
     *
     * The owner is created with model::create(), so its events
     * and automatic UUID work as usual. Then this model's
     * foreign key is filled in and saved.
     *
     * @param array $attributes Values of the owner.
     * @return model The owner that was created.
     */
    public function create(array $attributes)
    {
        $modelClass   = $this->query->get_model_class();
        $relatedModel = $modelClass::create($attributes);
        $relatedId    = $relatedModel->{$this->localKey};

        $fk = str_contains($this->foreignKey, '.')
            ? explode('.', $this->foreignKey)[1]
            : $this->foreignKey;

        $this->parent->{$fk} = $relatedId;
        $this->parent->save();

        return $relatedModel;
    }

    /**
     * Updates the owner.
     *
     * @param array $attributes Column => new value.
     * @return bool
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Clears this model's foreign key, saves it, and then deletes the owner.
     *
     * @return bool
     */
    public function delete()
    {
        $fk = str_contains($this->foreignKey, '.')
            ? explode('.', $this->foreignKey)[1]
            : $this->foreignKey;

        $this->parent->{$fk} = null;
        $this->parent->save();

        return $this->query->destroy();
    }
}
