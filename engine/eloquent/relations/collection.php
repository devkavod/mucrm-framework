<?php

namespace MUCRM\engine\eloquent\relations;

use ArrayObject;
use JsonSerializable;
use MUCRM\engine\eloquent\model;
use Stringable;

/**
 * Lista de resultados (models, objetos ou arrays), devolvida por get(), relações
 * has_many/belongs_to_many e pelo helper collect().
 *
 *   $characters = character::query()->where('AccountID', $login)->get();
 *
 *   $names = $characters->pluck('Name');
 *   $top   = $characters->sort_by('cLevel', 'desc')->take(5);
 *   $total = $characters->sum('Money');
 *
 * Os métodos que devolvem collection criam uma nova instância; a original não muda.
 * Os itens podem ser objetos ou arrays: as colunas são lidas dos dois formatos.
 */
class collection extends ArrayObject implements Stringable, JsonSerializable
{
    /**
     * @param mixed $items Itens; as chaves são descartadas (reindexadas a partir de 0).
     */
    public function __construct(mixed $items = [])
    {
        // Garante chaves numéricas sequenciais logo no nascimento
        parent::__construct(array_values((array) $items));
    }

    /**
     * JSON da collection.
     */
    public function __toString(): string
    {
        return $this->to_json();
    }

    /**
     * Suporte nativo para json_encode($collection)
     */
    public function jsonSerialize(): array
    {
        return $this->getArrayCopy();
    }

    /**
     * @param int $options Flags de json_encode() (ex.: JSON_PRETTY_PRINT).
     */
    public function to_json(int $options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options);
    }

    /**
     * @return list<mixed> Itens como array.
     */
    public function get_items(): array
    {
        return $this->getArrayCopy();
    }

    /** Indica se a collection não tem itens. */
    public function is_empty(): bool
    {
        return $this->count() === 0;
    }

    /** Indica se a collection tem ao menos um item. */
    public function is_not_empty(): bool
    {
        return !$this->is_empty();
    }

    /**
     * Helper interno para ler propriedades independentemente de ser Array ou Objeto.
     */
    protected function value_retriever(mixed $item, string $key): mixed
    {
        if (is_object($item)) {
            return $item->$key ?? null;
        }

        return is_array($item) ? ($item[$key] ?? null) : null;
    }

    /**
     * Exclui do banco cada model da collection. Com $childRelation, exclui antes os
     * registros dessa relação (aceita caminho aninhado: 'characters.items').
     *
     * @param string|null $childRelation Relação a excluir antes de cada model.
     */
    public function drop(?string $childRelation = null): void
    {
        $nextRelation = null;

        if ($childRelation && str_contains($childRelation, '.')) {
            [$currentRelation, $nextRelation] = explode('.', $childRelation, 2);
        } else {
            $currentRelation = $childRelation;
        }

        foreach ($this as $item) {
            if ($currentRelation && is_object($item) && method_exists($item, $currentRelation)) {
                $item->$currentRelation()->drop($nextRelation);
            }

            if (is_object($item) && method_exists($item, 'delete')) {
                $item->delete();
            }
        }
    }

    // ─── Relações (somente quando os itens são models) ───────────────────────

    /**
     * Carrega relações em TODOS os models da collection com uma consulta por relação
     * (evita N+1 ao percorrer a lista). Sempre consulta o banco.
     *
     *   $characters = auth()->characters;
     *   $characters->load('account');                 // 1 consulta para todos
     *   $characters->load(['account' => fn ($q) => $q->select('memb___id', 'memb_name')]);
     *
     * Collections que não contêm models (ex.: collect([1, 2])) não são alteradas.
     *
     * @param array|string ...$relations
     * @return static
     */
    public function load($relations): static
    {
        $relations = is_string($relations) ? func_get_args() : (array) $relations;

        foreach ($this->models_by_class() as $models) {
            $defined = $this->defined_relations($models[0], $relations);

            if (!empty($defined)) {
                $models[0]->new_query()->load_relations($models, $defined);
            }
        }

        return $this;
    }

    /**
     * Mantém só as relações cujo primeiro nível existe no model (como model::load()).
     * Em collections com classes diferentes, cada classe carrega o que possui.
     */
    protected function defined_relations(model $model, array $relations): array
    {
        $valid = [];

        foreach ($relations as $name => $constraint) {
            $path = is_int($name) ? (string) $constraint : (string) $name;
            $base = explode('.', trim($path), 2)[0];

            if ($base === '' || !method_exists($model, $base)) {
                continue;
            }

            if (is_int($name)) {
                $valid[] = $constraint;
            } else {
                $valid[$name] = $constraint;
            }
        }

        return $valid;
    }

    /**
     * Igual a load(), mas só para os models em que a relação ainda não foi carregada.
     * Em caminhos aninhados ('characters.account') reaproveita os níveis já carregados.
     *
     * @param array|string ...$relations
     * @return static
     */
    public function load_missing($relations): static
    {
        $relations = is_string($relations) ? func_get_args() : (array) $relations;

        foreach ($this->models_by_class() as $models) {
            $this->load_missing_on($models, $this->defined_relations($models[0], $relations));
        }

        return $this;
    }

    /**
     * Models da collection agrupados por classe (itens que não são models são ignorados).
     *
     * @return array<string, array<int, model>>
     */
    protected function models_by_class(): array
    {
        $groups = [];

        foreach ($this as $item) {
            if ($item instanceof model) {
                $groups[get_class($item)][] = $item;
            }
        }

        return $groups;
    }

    /**
     * @param array<int, model> $models    Models da mesma classe.
     * @param array             $relations Relações no formato aceito por load().
     */
    protected function load_missing_on(array $models, array $relations): void
    {
        $tree = [];

        foreach ($relations as $name => $constraint) {
            if (is_int($name)) {
                [$name, $constraint] = [$constraint, null];
            }

            [$base, $rest] = array_pad(explode('.', trim((string) $name), 2), 2, null);

            if ($base === '') {
                continue;
            }

            $tree[$base] ??= ['self' => null, 'nested' => []];

            if ($rest === null || $rest === '') {
                $tree[$base]['self'] = $constraint;
            } else {
                $tree[$base]['nested'][$rest] = $constraint;
            }
        }

        foreach ($tree as $base => $node) {
            $missing = array_values(array_filter($models, fn (model $model) => !$model->relation_loaded($base)));

            // Carrega o nível base (com os aninhados) só onde ainda não existe.
            if (!empty($missing)) {
                $spec = [];

                if ($node['self'] instanceof \Closure) {
                    $spec[$base] = $node['self'];
                } else {
                    $spec[] = $base;
                }

                foreach ($node['nested'] as $rest => $constraint) {
                    if ($constraint instanceof \Closure) {
                        $spec["{$base}.{$rest}"] = $constraint;
                    } else {
                        $spec[] = "{$base}.{$rest}";
                    }
                }

                $missing[0]->new_query()->load_relations($missing, $spec);
            }

            // Onde o nível base já existia, desce e carrega só o que falta nos filhos.
            if (empty($node['nested'])) {
                continue;
            }

            $children = [];

            foreach ($models as $model) {
                if (in_array($model, $missing, true)) {
                    continue;
                }

                $value = $model->get_relations()[$base] ?? null;

                foreach (is_iterable($value) ? $value : [$value] as $child) {
                    if ($child instanceof model) {
                        $children[] = $child;
                    }
                }
            }

            if (!empty($children)) {
                $nested = [];

                foreach ($node['nested'] as $rest => $constraint) {
                    if ($constraint instanceof \Closure) {
                        $nested[$rest] = $constraint;
                    } else {
                        $nested[] = $rest;
                    }
                }

                (new self($children))->load_missing($nested);
            }
        }
    }

    /**
     * Executa o callback para cada item.
     *
     * @param callable(mixed): mixed $callback
     */
    public function each(callable $callback): self
    {
        foreach ($this as $item) {
            $callback($item);
        }

        return $this;
    }

    /**
     * @return list<mixed> Valores da coluna em cada item (null quando ausente).
     */
    public function pluck(string $column): array
    {
        return array_map(fn ($item) => $this->value_retriever($item, $column), $this->getArrayCopy());
    }

    /**
     * Itens para os quais o callback devolve true.
     *
     * @param callable(mixed): bool $callback
     */
    public function filter(callable $callback): self
    {
        return new self(array_values(array_filter($this->getArrayCopy(), $callback)));
    }

    /**
     * Nova collection com o resultado do callback para cada item.
     *
     * @param callable(mixed): mixed $callback
     */
    public function map(callable $callback): self
    {
        return new self(array_map($callback, $this->getArrayCopy()));
    }

    /**
     * Agrupa os itens pelo valor da coluna (itens com valor null são ignorados).
     *
     * @return array<string, self> Valor da coluna => collection.
     */
    public function group_by(string $column): array
    {
        $grouped = [];

        foreach ($this as $item) {
            $key = $this->value_retriever($item, $column);

            if ($key !== null) {

                $grouped[(string)$key][] = $item;
            }
        }

        return array_map(fn ($group) => new self($group), $grouped);
    }

    /** Soma dos valores da coluna. */
    public function sum(string $column): float|int
    {
        return array_sum($this->pluck($column));
    }

    /** Média dos valores da coluna (0 se a collection estiver vazia). */
    public function avg(string $column): float|int
    {
        $count = $this->count();

        return $count > 0 ? $this->sum($column) / $count : 0;
    }

    /**
     * Primeiro item, ou o primeiro para o qual o callback devolve true.
     *
     * @param callable(mixed): bool|null $callback
     * @return mixed null se não houver item.
     */
    public function first(?callable $callback = null)
    {
        if ($callback === null) {
            return $this->count() > 0 ? $this->getArrayCopy()[0] : null;
        }

        foreach ($this as $item) {
            if ($callback($item)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Último item, ou o último para o qual o callback devolve true.
     *
     * @param callable(mixed): bool|null $callback
     * @return mixed null se não houver item.
     */
    public function last(?callable $callback = null)
    {
        $data = $this->getArrayCopy();

        if ($callback === null) {
            return $this->count() > 0 ? end($data) : null;
        }

        for ($i = count($data) - 1; $i >= 0; $i--) {
            if ($callback($data[$i])) {
                return $data[$i];
            }
        }

        return null;
    }

    /**
     * Junta os valores da coluna em uma string. Valores vazios (null, '', 0) são ignorados.
     */
    public function implode(string $column, string $glue = ', '): string
    {
        return implode($glue, array_filter($this->pluck($column)));
    }

    /** Os primeiros $limit itens. */
    public function take(int $limit): self
    {
        return new self(array_slice($this->getArrayCopy(), 0, $limit));
    }

    /**
     * Ordena pelos valores da coluna (null conta como 0).
     *
     * @param string $column    Coluna usada na ordenação.
     * @param string $direction 'asc' ou 'desc'.
     */
    public function sort_by(string $column, string $direction = 'asc'): self
    {
        $data      = $this->getArrayCopy();
        $direction = strtolower($direction);

        usort($data, function ($a, $b) use ($column, $direction) {

            $valA = $this->value_retriever($a, $column) ?? 0;
            $valB = $this->value_retriever($b, $column) ?? 0;

            if ($valA == $valB) {
                return 0;
            }

            if ($direction === 'desc') {
                return ($valA < $valB) ? 1 : -1;
            }

            return ($valA > $valB) ? 1 : -1;
        });

        return new self(array_values($data));
    }
}
