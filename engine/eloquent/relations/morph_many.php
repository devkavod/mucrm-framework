<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * One-to-many polymorphic relation: one table (attachments, comments,
 * history) serves any model, storing the owner's type and key.
 *
 *   attachments: id, attachable_type, attachable_id, file_name
 *
 *   class customer extends model
 *   {
 *       public function attachments()
 *       {
 *           return $this->morph_many(attachment::class, 'attachable');
 *       }
 *   }
 *
 *   $customer->attachments;                         // WHERE attachable_id = ? AND attachable_type = 'customer'
 *   customer::with('attachments')->get();           // one query for the whole list
 *   $customer->attachments()->create(['file_name' => 'contrato.pdf']);
 *
 * The stored type is the model's alias in model::morph_map() or, with no map,
 * the class name.
 */
class morph_many extends has_many
{
    /** Type column (attachable_type). */
    protected string $morphType;

    /** Type value for this owner ('customer', or the class name). */
    protected string $morphClass;

    /**
     * @param builder $query    Query for the related model (attachment).
     * @param model   $parent   Owner (customer).
     * @param string  $type     Type column (attachable_type).
     * @param string  $id       Owner key column (attachable_id).
     * @param string  $localKey Owner key (customers.id).
     */
    public function __construct(builder $query, model $parent, string $type, string $id, string $localKey)
    {
        $this->morphType  = $type;
        $this->morphClass = $parent->get_morph_class();

        parent::__construct($query, $parent, $id, $localKey);
    }

    /**
     * Type column qualified with the related table.
     */
    public function get_qualified_morph_type(): string
    {
        return $this->query->get_table() . '.' . $this->morphType;
    }

    /**
     * Value stored in the type column for this owner.
     */
    public function get_morph_class(): string
    {
        return $this->morphClass;
    }

    /**
     * The owner key is sent as text: the id column (attachable_id) is usually text,
     * so it can serve owners with a numeric key and owners with a UUID. PostgreSQL
     * will not compare text with an integer, SQL Server would cast the column to a
     * number (and fail on a UUID), and MySQL would compare it as a number. As text,
     * all four databases compare the same way.
     */
    public function add_constraints(): void
    {
        $value = $this->get_eager_parent_key($this->parent);

        if ($value === null) {
            $this->constrain_to_nothing();
        } else {
            $this->query->where($this->foreignKey, '=', $value);
        }

        $this->query->where($this->get_qualified_morph_type(), '=', $this->morphClass);
    }

    /**
     * Owner key as text (see add_constraints()). Also used by with() and
     * with_count(), which match each row to its owner by this key.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        $key = parent::get_eager_parent_key($model);

        return $key === null || $key === '' ? null : (string) $key;
    }

    /**
     * where_has() / where_doesnt_have(): owner key cast to text.
     */
    public function add_exists_constraint(builder $query): void
    {
        $query->where_column_as_text($this->get_qualified_owner_key_name(), $this->get_qualified_foreign_key_name());
    }

    public function add_eager_constraints(array $models): void
    {
        parent::add_eager_constraints($models);

        $this->query->where($this->get_qualified_morph_type(), '=', $this->morphClass);
    }

    /**
     * Query for related rows of this owner type (where_has, with_count).
     */
    public function get_relation_query(): builder
    {
        $query = $this->get_query();

        $query->where($this->get_qualified_morph_type(), '=', $this->morphClass);

        return $query;
    }

    /**
     * Creates the related row with the owner's type and key already set.
     */
    public function create(array $attributes)
    {
        $attributes[$this->morphType] = $this->morphClass;

        return parent::create($attributes);
    }
}
