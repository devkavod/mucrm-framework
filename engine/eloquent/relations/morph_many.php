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

    /**
     * A chave do dono vai como texto: a coluna do id (attachable_id) costuma ser texto,
     * para servir a donos com chave numérica e com UUID. O PostgreSQL não compara texto
     * com inteiro, o SQL Server converteria a coluna em número (e falharia num UUID) e o
     * MySQL compararia como número. Como texto, os quatro bancos comparam igual.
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
     * Chave do dono como texto (veja add_constraints()). Vale também para o with() e o
     * with_count(), que casam cada linha com o dono por esta chave.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        $key = parent::get_eager_parent_key($model);

        return $key === null || $key === '' ? null : (string) $key;
    }

    /**
     * where_has() / where_doesnt_have(): chave do dono convertida em texto.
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
