<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Relação polimórfica "um para muitos": uma tabela (anexos, comentários,
 * histórico) atende qualquer model, guardando o tipo e a chave do dono.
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
 *   customer::with('attachments')->get();           // uma consulta para a lista toda
 *   $customer->attachments()->create(['file_name' => 'contrato.pdf']);
 *
 * O tipo gravado é o apelido do model em model::morph_map() ou, sem mapa, o
 * nome da classe.
 */
class morph_many extends has_many
{
    /** Coluna do tipo (attachable_type). */
    protected string $morphType;

    /** Valor do tipo deste dono ('customer' ou o nome da classe). */
    protected string $morphClass;

    /**
     * @param builder $query    Consulta do model relacionado (attachment).
     * @param model   $parent   Dono (customer).
     * @param string  $type     Coluna do tipo (attachable_type).
     * @param string  $id       Coluna da chave do dono (attachable_id).
     * @param string  $localKey Chave do dono (customers.id).
     */
    public function __construct(builder $query, model $parent, string $type, string $id, string $localKey)
    {
        $this->morphType  = $type;
        $this->morphClass = $parent->get_morph_class();

        parent::__construct($query, $parent, $id, $localKey);
    }

    /**
     * Coluna do tipo qualificada com a tabela relacionada.
     */
    public function get_qualified_morph_type(): string
    {
        return $this->query->get_table() . '.' . $this->morphType;
    }

    /**
     * Valor gravado na coluna do tipo para este dono.
     */
    public function get_morph_class(): string
    {
        return $this->morphClass;
    }

    public function add_constraints(): void
    {
        parent::add_constraints();

        $this->query->where($this->get_qualified_morph_type(), '=', $this->morphClass);
    }

    public function add_eager_constraints(array $models): void
    {
        parent::add_eager_constraints($models);

        $this->query->where($this->get_qualified_morph_type(), '=', $this->morphClass);
    }

    /**
     * Consulta dos relacionados deste tipo de dono (where_has, with_count).
     */
    public function get_relation_query(): builder
    {
        $query = $this->get_query();

        $query->where($this->get_qualified_morph_type(), '=', $this->morphClass);

        return $query;
    }

    /**
     * Cria o relacionado já com o tipo e a chave do dono.
     */
    public function create(array $attributes)
    {
        $attributes[$this->morphType] = $this->morphClass;

        return parent::create($attributes);
    }
}
