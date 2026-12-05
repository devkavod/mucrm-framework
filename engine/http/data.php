<?php

namespace MUCRM\engine\http;

use JsonSerializable;
use MUCRM\engine\eloquent\{model, pagination};
use MUCRM\engine\eloquent\relations\collection;
use Traversable;

/**
 * Transforma um model/array no JSON da API.
 *
 * Estenda em app/Http/Data (ex.: CharacterData) e implemente toArray().
 *
 * @package App\mucrm\engine\http
 */
abstract class data implements JsonSerializable
{
    protected mixed $source;

    public function __construct(mixed $source)
    {
        $this->source = $source;
    }

    abstract public function to_array(): array;

    public static function make(mixed $source): static
    {
        return new static($source);
    }

    /**
     * Transforma lista, Collection ou itens de um Pagination em array de arrays.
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
     * Mescla chaves no toArray() só se a condição for verdadeira.
     */
    protected function merge_when(bool $condition, array $data): array
    {
        return $condition ? $data : [];
    }

    /**
     * Só lê a relação se já foi eager-loaded (não dispara lazy load).
     *
     * @param callable|null $callback fn($related): mixed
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
     * @param class-string<Data> $dataClass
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

    protected function relation_loaded(string $relation): bool
    {
        return $this->source instanceof model
            && $this->source->relation_loaded($relation);
    }

    public function resolve(): mixed
    {
        return $this->source;
    }

    public function jsonSerialize(): array
    {
        return $this->to_array();
    }

    public function to_json(int $flags = 0): string
    {
        return json_encode($this->to_array(), $flags | JSON_UNESCAPED_UNICODE);
    }
}
