<?php

namespace MUCRM\engine\http;

use JsonSerializable;
use MUCRM\engine\eloquent\{model, pagination};
use MUCRM\engine\eloquent\relations\collection;
use Traversable;

/**
 * Data object: transforma um model, objeto ou array no formato de resposta da API.
 *
 * Crie com `php mucrm make:data character` (gera app/http/data/character_data.php)
 * e implemente to_array():
 *
 *   class character_data extends data
 *   {
 *       public function to_array(): array
 *       {
 *           return [
 *               'name'  => $this->name,
 *               'level' => $this->level,
 *               ...$this->merge_relation('guild', guild_data::class),
 *           ];
 *       }
 *   }
 *
 *   json(character_data::make($character)->to_array());
 *   json(character_data::paginated($paginator));
 */
abstract class data implements JsonSerializable
{
    /** Model, objeto ou array original que está sendo transformado. */
    protected mixed $source;

    /**
     * @param mixed $source Model, objeto ou array a transformar. Prefira data::make().
     */
    public function __construct(mixed $source)
    {
        $this->source = $source;
    }

    /**
     * Define o formato de saída do item.
     *
     * @return array<string, mixed>
     */
    abstract public function to_array(): array;

    /**
     * Cria a instância a partir do model, objeto ou array de origem.
     */
    public static function make(mixed $source): static
    {
        return new static($source);
    }

    /**
     * Transforma uma lista, collection ou os itens de uma pagination em array de arrays.
     */
    public static function collection(mixed $items): array
    {
        if ($items === null || $items === []) {
            return [];
        }

        if ($items instanceof Pagination) {
            $items = $items->items;
        }

        if ($items instanceof Collection) {
            $items = $items->getArrayCopy();
        }

        if ($items instanceof Traversable) {
            $items = iterator_to_array($items);
        }

        if (!is_array($items) || $items === []) {
            return [];
        }

        $result = [];

        foreach ($items as $item) {
            $result[] = (new static($item))->to_array();
        }

        return $result;
    }

    /**
     * Lista paginada no formato data + meta.
     */
    public static function paginated(Pagination $paginator): array
    {
        return [
            'data' => static::collection($paginator->items),
            'meta' => [
                'total'        => $paginator->total,
                'per_page'     => $paginator->perPage,
                'current_page' => $paginator->currentPage,
                'last_page'    => $paginator->lastPage,
                'has_more'     => $paginator->has_more_pages(),
            ],
        ];
    }

    /**
     * Atributos do objeto/array original via $this->name.
     */
    public function __get(string $name): mixed
    {
        if (is_object($this->source)) {
            return $this->source->{$name} ?? null;
        }

        if (is_array($this->source)) {
            return $this->source[$name] ?? null;
        }

        return null;
    }

    /**
     * Permite isset($this->campo) sobre o item original (atributos e relações carregadas).
     */
    public function __isset(string $name): bool
    {
        if ($this->source instanceof model) {
            return $this->source->relation_loaded($name)
                || array_key_exists($name, $this->source->get_attributes());
        }

        if (is_object($this->source)) {
            return isset($this->source->{$name});
        }

        return is_array($this->source) && array_key_exists($name, $this->source);
    }

    /**
     * Inclui o valor só se a condição for verdadeira.
     */
    protected function when(bool $condition, mixed $value, mixed $default = null): mixed
    {
        if (!$condition) {
            return $default;
        }

        return is_callable($value) ? $value() : $value;
    }

    /**
     * Mescla chaves no to_array() só se a condição for verdadeira.
     */
    protected function merge_when(bool $condition, array $data): array
    {
        return $condition ? $data : [];
    }

    /**
     * Só lê a relação se já foi carregada com with() (não dispara lazy loading).
     *
     * @param string        $relation Nome do método da relação no model.
     * @param callable|null $callback fn($related): mixed — transforma o valor carregado.
     * @param mixed         $default  Valor quando a relação não está carregada.
     */
    protected function when_loaded(string $relation, ?callable $callback = null, mixed $default = null): mixed
    {
        if (!$this->relation_loaded($relation)) {
            return $default;
        }

        $related = $this->source->{$relation};

        return $callback ? $callback($related) : $related;
    }

    /**
     * Mescla a relação transformada só se ela já estiver carregada.
     *
     *   ...$this->merge_relation('guild', guild_data::class)   // ['guild' => [...]]
     *
     * @param string              $relation  Nome do método da relação no model.
     * @param class-string<data>  $dataClass Data object usado para transformar a relação.
     * @param string|null         $key       Chave no resultado (padrão: nome da relação).
     */
    protected function merge_relation(string $relation, string $dataClass, ?string $key = null): array
    {
        $key = $key ?? $relation;

        if (!$this->relation_loaded($relation)) {
            return [];
        }

        $related = $this->source->{$relation};

        if ($related === null) {
            return [$key => null];
        }

        if (is_array($related) || $related instanceof Collection || $related instanceof Pagination) {
            return [$key => $dataClass::collection($related)];
        }

        return [$key => (new $dataClass($related))->to_array()];
    }

    /**
     * Indica se a origem é um model com a relação já carregada.
     */
    protected function relation_loaded(string $relation): bool
    {
        return $this->source instanceof model
            && $this->source->relation_loaded($relation);
    }

    /**
     * Retorna o model, objeto ou array original, sem transformação.
     */
    public function resolve(): mixed
    {
        return $this->source;
    }

    /**
     * Permite usar a instância direto em json_encode().
     */
    public function jsonSerialize(): array
    {
        return $this->to_array();
    }

    /**
     * Converte o resultado de to_array() em JSON (UTF-8 sem escapes).
     */
    public function to_json(int $flags = 0): string
    {
        return json_encode($this->to_array(), $flags | JSON_UNESCAPED_UNICODE);
    }
}
