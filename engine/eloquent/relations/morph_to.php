<?php

namespace MUCRM\engine\eloquent\relations;

use Closure;
use LogicException;
use MUCRM\engine\eloquent\{builder, model};

/**
 * Lado inverso da polimórfica: o registro (anexo, comentário) aponta para um
 * dono de qualquer tipo.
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
 *   attachment::with('attachable')->get();          // uma consulta por tipo de dono
 *   $attachment->attachable()->associate($invoice); // preenche tipo e chave (salve depois)
 *
 * where_has e with_count não funcionam em morph_to: o dono pode estar em
 * qualquer tabela. Filtre pelo tipo (where('attachable_type', 'invoice')).
 */
class morph_to extends relation
{
    /** Nome da relação no model (attachable). */
    protected string $name;

    /** Coluna do tipo no registro (attachable_type). */
    protected string $morphType;

    /** Chave do dono configurada; null usa a chave primária de cada tipo. */
    protected ?string $ownerKey;

    /**
     * @param model       $parent   Registro que aponta (attachment).
     * @param string      $name     Nome da relação (attachable).
     * @param string      $type     Coluna do tipo (attachable_type).
     * @param string      $id       Coluna da chave do dono (attachable_id).
     * @param string|null $ownerKey Chave do dono (padrão: a PK do model do tipo).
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
            // Sem tipo: a consulta não é usada (constrain_to_nothing abaixo).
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
     * O dono (ou null).
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Aponta o registro para este dono: preenche tipo e chave. Não salva.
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
     * Desfaz o vínculo: tipo e chave voltam a null. Não salva.
     */
    public function dissociate(): model
    {
        $this->parent->force_fill([$this->morphType => null, $this->foreignKey => null]);
        $this->parent->set_relation($this->name, null);

        return $this->parent;
    }

    /**
     * Eager load: agrupa os registros pelo tipo e faz uma consulta por tipo
     * (blocos de 1000 chaves, abaixo do limite de parâmetros do SQL Server).
     *
     * @param array<int, model>     $models     Registros que apontam (attachments).
     * @param string                $name       Nome da relação.
     * @param Closure|null          $constraint Filtro aplicado à consulta de cada tipo.
     * @param array<int|string,mixed> $nested   Relações aninhadas (with) dos donos.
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
     * Chave para casar o id gravado com o dono lido do banco. UUID não diferencia
     * maiúsculas: o SQL Server devolve UNIQUEIDENTIFIER em maiúsculas, e o id gravado
     * na coluna de texto costuma estar em minúsculas.
     */
    private static function match_key(mixed $id): string
    {
        $id = (string) $id;

        return \MUCRM\engine\support\str::is_uuid($id) ? strtolower($id) : $id;
    }

    // ─── Não suportado em morph_to ──────────────────────────────────────────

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
