<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * One-to-many relation for a table shared by several models (attachments, comments, history).
 * Each row stores which model is its owner and the owner's key. This is called polymorphic.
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
 * The type stored is the short name of the model in model::morph_map() or, without one,
 * the class name.
 */
class morph_many extends has_many
{
    /** Type column (attachable_type). */
    protected string $morphType;

    /** What is stored in the type column for this owner ('customer', or the class name). */
    protected string $morphClass;

    /**
     * @param builder $query    Query of the related model (attachment).
     * @param model   $parent   Owner (customer).
     * @param string  $type     Column with the owner's type (attachable_type).
     * @param string  $id       Column with the owner's key (attachable_id).
     * @param string  $localKey Owner key (customers.id).
     */
    public function __construct(builder $query, model $parent, string $type, string $id, string $localKey)
    {
        $this->morphType  = $type;
        $this->morphClass = $parent->get_morph_class();

        parent::__construct($query, $parent, $id, $localKey);
    }

    /**
     * Type column with the table name in front.
     */
    public function get_qualified_morph_type(): string
    {
        return $this->query->get_table() . '.' . $this->morphType;
    }

    /**
     * What is stored in the type column for this owner.
     */
    public function get_morph_class(): string
    {
        return $this->morphClass;
    }

    /**
     * Limits the query to the rows of this owner. The key is sent as text, because the
     * id column (attachable_id) is usually text: it has to accept numbers and UUIDs. PostgreSQL
     * does not compare text with an integer, SQL Server would turn the column into a
     * number (and give an error on a UUID), and MySQL would compare as numbers. As text,
     * the comparison is the same in all the databases.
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
     * Owner's key as text (see add_constraints()). with() and with_count() also use it
     * to know the owner of each row.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        $key = parent::get_eager_parent_key($model);

        return $key === null || $key === '' ? null : (string) $key;
    }

    /**
     * Used by where_has() and where_doesnt_have(): compares the owner's key as text.
     */
    public function add_exists_constraint(builder $query): void
    {
        $query->where_column_as_text($this->get_qualified_owner_key_name(), $this->get_qualified_foreign_key_name());
    }

    /** The owner's key is compared as text. */
    public function compares_as_text(): bool
    {
        return true;
    }

    /** Limits the query to the rows of several owners, all of this type (with()). */
    public function add_eager_constraints(array $models): void
    {
        parent::add_eager_constraints($models);

        $this->query->where($this->get_qualified_morph_type(), '=', $this->morphClass);
    }

    /**
     * Query of the related rows of this type of owner (where_has, with_count).
     */
    public function get_relation_query(): builder
    {
        $query = $this->get_query();

        $query->where($this->get_qualified_morph_type(), '=', $this->morphClass);

        return $query;
    }

    /**
     * Creates the related record, already with the owner's type and key.
     */
    public function create(array $attributes)
    {
        return $this->create_related($attributes, [
            $this->foreignKey => $this->parent->{$this->localKey},
            $this->morphType  => $this->morphClass,
        ]);
    }
}
