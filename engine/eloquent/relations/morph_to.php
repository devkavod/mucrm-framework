<?php

namespace MUCRM\engine\eloquent\relations;

use Closure;
use LogicException;
use MUCRM\engine\eloquent\{builder, model};

/**
 * The other side of morph_many and morph_one: from the record (attachment, comment) to its
 * owner, which can be of any model.
 *
 *   class attachment extends model
 *   {
 *       public function attachable()
 *       {
 *           return $this->morph_to('attachable');   // attachable_type + attachable_id
 *       }
 *   }
 *
 *   $attachment->attachable;                        // customer, supplier, invoice...
 *   attachment::with('attachable')->get();          // one query for each type of owner
 *   $attachment->attachable()->associate($invoice); // fills in type and key (call save() afterwards)
 *
 * where_has and with_count do not work here, because the owner can be in any
 * table. Filter by the type: where('attachable_type', 'invoice').
 */
class morph_to extends relation
{
    /** Name of the relation on the model (attachable). */
    protected string $name;

    /** Column with the owner's type (attachable_type). */
    protected string $morphType;

    /** Owner's key; null uses the primary key of each type. */
    protected ?string $ownerKey;

    /**
     * @param model       $parent   Record that has an owner (attachment).
     * @param string      $name     Name of the relation (attachable).
     * @param string      $type     Column with the owner's type (attachable_type).
     * @param string      $id       Column with the owner's key (attachable_id).
     * @param string|null $ownerKey Owner's key (default: the primary key of its model).
     */
    public function __construct(model $parent, string $name, string $type, string $id, ?string $ownerKey = null)
    {
        $this->name      = $name;
        $this->morphType = $type;
        $this->ownerKey  = $ownerKey;

        $typeValue = $parent->get_attributes()[$type] ?? null;

        if ($typeValue !== null && $typeValue !== '') {
            $class = model::resolve_morph_class((string) $typeValue);
            $owner = new $class();
            $query = $owner->new_query();
            $key   = $ownerKey ?? $owner->get_key_name();
        } else {
            // Without a type there is no owner: any query works here, because it will return no rows (see below).
            $query = $parent->new_query();
            $key   = $ownerKey ?? 'id';
        }

        parent::__construct($query, $parent, $id, $key);

        $hasOwner = $typeValue !== null && $typeValue !== '' && $this->raw_attribute($parent, $id) !== null;

        $this->link_to_parent(fn () => $hasOwner ? $this->add_constraints() : $this->constrain_to_nothing());
    }

    /** Limits the query to the owner of this record. */
    public function add_constraints(): void
    {
        $this->query->where($this->localKey, '=', $this->raw_attribute($this->parent, $this->foreignKey));
    }

    /**
     * Returns the owner, or null when there is none.
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Makes this model the owner of the record: fills in type and key. It does not save.
     */
    public function associate(model $owner): model
    {
        $key = $this->ownerKey ?? $owner->get_key_name();

        $this->parent->force_fill([
            $this->morphType  => $owner->get_morph_class(),
            $this->foreignKey => $owner->get_attributes()[$key] ?? null,
        ]);

        $this->parent->set_relation($this->name, $owner);

        return $this->parent;
    }

    /**
     * Removes the owner: type and key become null. It does not save.
     */
    public function dissociate(): model
    {
        $this->parent->force_fill([$this->morphType => null, $this->foreignKey => null]);
        $this->parent->set_relation($this->name, null);

        return $this->parent;
    }

    /**
     * Loads the owners of several records (with()): one query for each type
     * of owner (for each 1000 keys, to respect SQL Server's limit of values).
     *
     * @param array<int, model>     $models     Records that have an owner (attachments).
     * @param string                $name       Name of the relation.
     * @param Closure|null          $constraint Function that adds conditions to each query.
     * @param array<int|string,mixed> $nested   Relations to load on the owners (with).
     */
    public function eager_load(array $models, string $name, ?Closure $constraint, array $nested): void
    {
        $byType = [];

        foreach ($models as $model) {
            $type = $model->get_attributes()[$this->morphType] ?? null;
            $id   = $this->raw_attribute($model, $this->foreignKey);

            if ($type === null || $type === '' || $id === null || $id === '') {
                continue;
            }

            $byType[(string) $type][(string) $id] = $id;
        }

        $owners = [];

        foreach ($byType as $type => $ids) {
            $class    = model::resolve_morph_class($type);
            $instance = new $class();
            $key      = $this->ownerKey ?? $instance->get_key_name();

            foreach (array_chunk(array_values($ids), 1000) as $chunk) {
                $query = $instance->new_query()->where_in($key, $chunk);

                if ($constraint !== null) {
                    $constraint($query);
                }

                if ($nested !== []) {
                    $query->with($nested);
                }

                foreach ($query->get() as $owner) {
                    $owners[$type][self::match_key($owner->get_attributes()[$key] ?? '')] = $owner;
                }
            }
        }

        foreach ($models as $model) {
            $type = (string) ($model->get_attributes()[$this->morphType] ?? '');
            $id   = self::match_key($this->raw_attribute($model, $this->foreignKey) ?? '');

            $model->set_relation($name, $owners[$type][$id] ?? null);
        }
    }

    /**
     * Text used to compare the stored id with the owner's key. In a UUID, upper and lower
     * case are the same: SQL Server returns it in upper case, and the text column
     * usually has it in lower case.
     */
    private static function match_key(mixed $id): string
    {
        $id = (string) $id;

        return \MUCRM\engine\support\str::is_uuid($id) ? strtolower($id) : $id;
    }

    // Does not work in morph_to

    /** Always throws an error: the owner can be in any table. */
    public function get_qualified_foreign_key_name(): string
    {
        throw new LogicException('where_has/with_count não funcionam em morph_to: o dono pode estar em qualquer tabela. Filtre pela coluna do tipo.');
    }

    /** Always throws an error: the owner can be in any table. */
    public function get_qualified_owner_key_name(): string
    {
        return $this->get_qualified_foreign_key_name();
    }

    /** Always throws an error: with() uses eager_load() here. */
    public function add_eager_constraints(array $models): void
    {
        throw new LogicException('morph_to carrega pelo eager_load() (uma consulta por tipo).');
    }

    /** Always throws an error: the owner can be in any table. */
    public function get_eager_match_column(): string
    {
        return $this->get_qualified_foreign_key_name();
    }

    /** Value of the column with the owner's key. */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->foreignKey);
    }
}
