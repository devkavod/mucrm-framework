<?php

namespace MUCRM\engine\eloquent\relations;

use ArrayObject;
use JsonSerializable;
use MUCRM\engine\eloquent\model;
use Stringable;

/**
 * A list of results (models, objects, or arrays). It is what get(), the relations
 * that return many records, and the collect() function return.
 *
 *   $orders = order::query()->where('customer_id', $customerId)->get();
 *
 *   $codes = $orders->pluck('code');
 *   $top   = $orders->sort_by('total', 'desc')->take(5);
 *   $total = $orders->sum('total');
 *
 * Methods that return a collection create a new one; the original does not change.
 * Items may be objects or arrays: the columns are read from both.
 */
class collection extends ArrayObject implements Stringable, JsonSerializable
{
    /**
     * @param mixed $items Items. Their keys are lost: the list is numbered from 0.
     */
    public function __construct(mixed $items = [])
    {
        // Number the items from 0
        parent::__construct(array_values((array) $items));
    }

    /**
     * The collection as JSON text.
     */
    public function __toString(): string
    {
        return $this->to_json();
    }

    /**
     * Called by json_encode() to know what to write.
     */
    public function jsonSerialize(): array
    {
        return $this->getArrayCopy();
    }

    /**
     * @param int $options json_encode() flags (e.g. JSON_PRETTY_PRINT).
     */
    public function to_json(int $options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options);
    }

    /**
     * @return list<mixed> Items as an array.
     */
    public function get_items(): array
    {
        return $this->getArrayCopy();
    }

    /** Whether the collection has no items. */
    public function is_empty(): bool
    {
        return $this->count() === 0;
    }

    /** Whether the collection has at least one item. */
    public function is_not_empty(): bool
    {
        return !$this->is_empty();
    }

    /**
     * Reads a column of an item, which can be an array or an object.
     */
    protected function value_retriever(mixed $item, string $key): mixed
    {
        if (is_object($item)) {
            return $item->$key ?? null;
        }

        return is_array($item) ? ($item[$key] ?? null) : null;
    }

    /**
     * Deletes each model of the collection from the database. With $childRelation, first
     * deletes the rows of that relation ('orders.items' also works).
     *
     * @param string|null $childRelation Relation to delete before each model.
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

    // Relations (only when the items are models)

    /**
     * Loads relations on all the models of the collection, with one query per relation
     * instead of one per model. It always runs the query, even if they were already loaded.
     *
     *   $orders = auth()->orders;
     *   $orders->load('customer');                    // 1 query for all of them
     *   $orders->load(['customer' => fn ($q) => $q->select('id', 'name')]);
     *
     * A collection without models (e.g. collect([1, 2])) stays as it is.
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
     * Keeps only the relations that exist on the model (like model::load()).
     * If the collection has models of several classes, each one loads what it has.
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
     * The same as load(), but only for the models that do not have the relation loaded.
     * In 'orders.customer', the orders already loaded are used.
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
     * Models of the collection separated by class (items that are not models are skipped).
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
     * Loads what is missing on models of the same class.
     *
     * @param array<int, model> $models    Models of the same class.
     * @param array             $relations Relations in the shape accepted by load().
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

            // Load the first relation of the path only on the models that do not have it.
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

            // On the others, go to the related models and load only what they are missing.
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
     * Calls the function with each item.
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
     * Values of one column.
     *
     * @return list<mixed> One value per item (null when it does not have the column).
     */
    public function pluck(string $column): array
    {
        return array_map(fn ($item) => $this->value_retriever($item, $column), $this->getArrayCopy());
    }

    /**
     * Returns only the items for which the function returns true.
     *
     * @param callable(mixed): bool $callback
     */
    public function filter(callable $callback): self
    {
        return new self(array_values(array_filter($this->getArrayCopy(), $callback)));
    }

    /**
     * Returns a new collection with what the function returns for each item.
     *
     * @param callable(mixed): mixed $callback
     */
    public function map(callable $callback): self
    {
        return new self(array_map($callback, $this->getArrayCopy()));
    }

    /**
     * Separates the items by the value of a column (items with null are skipped).
     *
     * @return array<string, self> Column value => collection.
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

    /** Sum of the column values. */
    public function sum(string $column): float|int
    {
        return array_sum($this->pluck($column));
    }

    /** Average of the column values (0 when the collection is empty). */
    public function avg(string $column): float|int
    {
        $count = $this->count();

        return $count > 0 ? $this->sum($column) / $count : 0;
    }

    /**
     * First item, or the first one for which the function returns true.
     *
     * @param callable(mixed): bool|null $callback
     * @return mixed null when there is no item.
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
     * Last item, or the last one for which the function returns true.
     *
     * @param callable(mixed): bool|null $callback
     * @return mixed null when there is no item.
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
     * Joins the values of a column in one text. Empty values (null, '', 0) are skipped.
     */
    public function implode(string $column, string $glue = ', '): string
    {
        return implode($glue, array_filter($this->pluck($column)));
    }

    /** The first $limit items. */
    public function take(int $limit): self
    {
        return new self(array_slice($this->getArrayCopy(), 0, $limit));
    }

    /**
     * Sorts by the column values (null counts as 0).
     *
     * @param string $column    Column used for sorting.
     * @param string $direction 'asc' or 'desc'.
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
