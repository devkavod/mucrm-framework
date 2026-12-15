<?php

namespace MUCRM\engine\eloquent\relations;

use Closure;
use LogicException;
use MUCRM\engine\eloquent\{builder, model};

/**
 * Inverse side of a polymorphic relation: the record (attachment, comment)
 * points at an owner of any type.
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
 *   attachment::with('attachable')->get();          // one query per owner type
 *   $attachment->attachable()->associate($invoice); // fills type and key (save afterwards)
 *
 * where_has and with_count do not work on morph_to: the owner can live in
 * any table. Filter by type (where('attachable_type', 'invoice')).
 */
class morph_to extends relation
{
    /** Relation name on the model (attachable). */
    protected string $name;

    /** Type column on the record (attachable_type). */
    protected string $morphType;

    /** Configured owner key; null uses each type's primary key. */
    protected ?string $ownerKey;

    /**
     * @param model       $parent   Record that points at the owner (attachment).
     * @param string      $name     Relation name (attachable).
     * @param string      $type     Type column (attachable_type).
     * @param string      $id       Owner key column (attachable_id).
     * @param string|null $ownerKey Owner key (default: the type model's primary key).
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
            // No type: the query is unused (constrain_to_nothing below).
            $query = $parent->new_query();
            $key   = $ownerKey ?? 'id';
        }

        parent::__construct($query, $parent, $id, $key);

        if ($typeValue !== null && $typeValue !== '' && $this->raw_attribute($parent, $id) !== null) {
            $this->add_constraints();
        } else {
            $this->constrain_to_nothing();
        }
    }

    public function add_constraints(): void
    {
        $this->query->where($this->localKey, '=', $this->raw_attribute($this->parent, $this->foreignKey));
    }

    /**
     * The owner, or null.
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Points the record at this owner: fills type and key. Does not save.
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
     * Clears the link: type and key go back to null. Does not save.
     */
    public function dissociate(): model
    {
        $this->parent->force_fill([$this->morphType => null, $this->foreignKey => null]);
        $this->parent->set_relation($this->name, null);

        return $this->parent;
    }

    /**
     * Eager load: groups records by type and runs one query per type
     * (chunks of 1000 keys, under the SQL Server parameter limit).
     *
     * @param array<int, model>     $models     Records that point at an owner (attachments).
     * @param string                $name       Relation name.
     * @param Closure|null          $constraint Filter applied to each type's query.
     * @param array<int|string,mixed> $nested   Nested relations (with) of the owners.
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
     * Key used to match the stored id with the owner read from the database. UUIDs
     * are case-insensitive: SQL Server returns UNIQUEIDENTIFIER in uppercase, and the
     * id stored in the text column is usually lowercase.
     */
    private static function match_key(mixed $id): string
    {
        $id = (string) $id;

        return \MUCRM\engine\support\str::is_uuid($id) ? strtolower($id) : $id;
    }

    // Not supported on morph_to

    public function get_qualified_foreign_key_name(): string
    {
        throw new LogicException('where_has/with_count não funcionam em morph_to: o dono pode estar em qualquer tabela. Filtre pela coluna do tipo.');
    }

    public function get_qualified_owner_key_name(): string
    {
        return $this->get_qualified_foreign_key_name();
    }

    public function add_eager_constraints(array $models): void
    {
        throw new LogicException('morph_to carrega pelo eager_load() (uma consulta por tipo).');
    }

    public function get_eager_match_column(): string
    {
        return $this->get_qualified_foreign_key_name();
    }

    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->foreignKey);
    }
}
