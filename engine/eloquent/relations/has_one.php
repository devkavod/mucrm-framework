<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * One-to-one relation: the foreign key is in the other table.
 * Example: a user has one profile (profiles.user_id).
 */
class has_one extends relation
{
    /**
     * Prepares the query of the related row. When the parent already has its key,
     * the query looks only for its row.
     *
     * @param builder $query Query of the related table (profiles).
     * @param model $parent Model that has the relation (user).
     * @param string $foreignKey Column of the related table that points to the parent (user_id).
     * @param string $localKey Key of the parent (id).
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        // Reads the attribute directly, because $parent->name could load a relation by mistake.
        // The query is only limited when the parent has the key.
        $this->link_to_parent(function (): void {
            if ($this->parent->get_attribute($this->localKey) !== null) {
                $this->add_constraints();
            } else {
                // A parent without a key: no rows. (Comparing with '0' could find a row whose foreign key is '0'.)
                $this->constrain_to_nothing();
            }
        });
    }

    /**
     * Parent's key with the table name in front.
     *
     * @return string E.g. 'users.id'
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Foreign key with the table name in front.
     *
     * @return string E.g. 'profiles.user_id'
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Limits the query to the row of this parent.
     *
     * WHERE foreign key = parent's key.
     */
    public function add_constraints(): void
    {
        $value = $this->parent->get_attribute($this->localKey);

        if ($value !== null) {
            $this->query->where($this->foreignKey, '=', $value);
        }
    }

    /**
     * Limits the query to the rows of several parents at once (with()).
     *
     * Takes the keys of the parents and searches the rows of all of them with one WHERE IN.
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
     * Returns the related record, or null when there is none.
     *
     * @return model|null
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Creates the related record, already with the foreign key. It is created with
     * model::create(), so its events and automatic UUID work as usual.
     *
     * @param array $attributes Values of the new record.
     * @return model The record that was created.
     */
    public function create(array $attributes)
    {
        return $this->create_related($attributes, [$this->foreignKey => $this->parent->get_attribute($this->localKey)]);
    }

    /**
     * Updates the related record.
     *
     * @param array $attributes Column => new value.
     * @return bool
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Deletes the related record.
     *
     * @return bool
     */
    public function delete()
    {
        return $this->query->destroy();
    }
}
