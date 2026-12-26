<?php

namespace MUCRM\engine\http;

use JsonSerializable;
use MUCRM\engine\auth\permissions;
use MUCRM\engine\eloquent\{model, pagination};
use MUCRM\engine\eloquent\relations\collection;
use Traversable;

/**
 * Data object: describes an app item in both directions.
 *
 *   - Output: to_array() formats the model, object, or array for the response (API or Inertia).
 *   - Input: rules() and authorize() validate what arrives from the form.
 *
 * Create one with `php mucrm make:data employee` (writes app/http/data/employee_data.php).
 *
 * Output:
 *
 *   class employee_data extends data
 *   {
 *       public function to_array(): array
 *       {
 *           return [
 *               'name'  => $this->name,
 *               'email' => $this->email,
 *               ...$this->merge_relation('department', department_data::class),
 *           ];
 *       }
 *   }
 *
 *   json(employee_data::make($employee)->to_array());
 *   json(employee_data::paginated($paginator));
 *
 * Input:
 *
 *   class product_data extends data
 *   {
 *       public function rules(): array
 *       {
 *           return [
 *               'name' => 'required|max:120',
 *               'slug' => "required|unique:products,slug,{$this->id}", // on edit, ignore this row
 *           ];
 *       }
 *
 *       public function authorize(): bool
 *       {
 *           return can('product.edit', $this->resolve());
 *       }
 *   }
 *
 *   product::create(product_data::validate());          // create
 *   $product->update(product_data::validate($product)); // edit: $this->id is the product's
 */
abstract class data implements JsonSerializable
{
    /** Original model, object, or array being transformed. */
    protected mixed $source;

    /**
     * @param mixed $source Model, object, or array to transform. Prefer data::make().
     */
    public function __construct(mixed $source)
    {
        $this->source = $source;
    }

    /**
     * Sets the item's output shape. Without an override, returns the item as an array.
     *
     * @return array<string, mixed>
     */
    public function to_array(): array
    {
        if ($this->source instanceof model) {
            return $this->source->to_array();
        }

        if (is_object($this->source)) {
            return get_object_vars($this->source);
        }

        return is_array($this->source) ? $this->source : [];
    }

    /**
     * Input validation rules, in the validator's format:
     * ['email' => 'required|email', 'price' => 'required|numeric'].
     *
     * Inside them, $this->field reads the item being edited (null on create).
     * Each field accepts a string or a list (for a regex with | and app rules as objects).
     *
     * @return array<string, string|list<mixed>>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * Custom messages per field or rule: ['email.required' => 'Enter the email.'].
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * Field names in messages: ['document' => 'Tax ID', 'zip' => 'ZIP'].
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [];
    }

    /**
     * Who may submit? false stops with 403 before validation.
     * Use the permissions in app/permissions.php: return can('product.create');
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Checks authorize() and validates the current request with rules().
     *
     * Returns only the rule fields, ready for create()/update(). On error, it goes
     * back to the form with the errors (on Inertia, in props.errors) or answers 422 as JSON.
     *
     *   product::create(product_data::validate());
     *   $product->update(product_data::validate($product));
     *
     * @param mixed $source Item being edited (null on create).
     * @return array<string, mixed>
     */
    public static function validate(mixed $source = null): array
    {
        $data = new static($source);

        if (!$data->authorize()) {
            permissions::deny();
        }

        return request()->check($data->rules(), $data->messages(), $data->attributes());
    }

    /**
     * Builds the instance from the source model, object, or array.
     */
    public static function make(mixed $source): static
    {
        return new static($source);
    }

    /**
     * Turns a list, a collection, or a pagination's items into an array of arrays.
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
     * Paginated list in the data + meta shape.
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
     * Attributes of the original object or array via $this->name.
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
     * Allows isset($this->field) on the original item (attributes and loaded relations).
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
     * Returns $value only when the condition is true; otherwise returns $default.
     */
    protected function when(bool $condition, mixed $value, mixed $default = null): mixed
    {
        if (!$condition) {
            return $default;
        }

        return is_callable($value) ? $value() : $value;
    }

    /**
     * Adds these keys to to_array() only when the condition is true.
     */
    protected function merge_when(bool $condition, array $data): array
    {
        return $condition ? $data : [];
    }

    /**
     * Reads the relation only if it was already loaded with with(). It never runs a new query.
     *
     * @param string        $relation Relation method name on the model.
     * @param callable|null $callback fn($related): mixed — transforms the loaded value.
     * @param mixed         $default  Value when the relation is not loaded.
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
     * Adds the relation, already converted by $dataClass, only if it was loaded with with().
     *
     *   ...$this->merge_relation('department', department_data::class)   // ['department' => [...]]
     *
     * @param string              $relation  Relation method name on the model.
     * @param class-string<data>  $dataClass Data object used to transform the relation.
     * @param string|null         $key       Key in the result (default: the relation name).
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
     * Whether the source is a model with the relation already loaded.
     */
    protected function relation_loaded(string $relation): bool
    {
        return $this->source instanceof model
            && $this->source->relation_loaded($relation);
    }

    /**
     * Returns the original model, object, or array, untransformed.
     */
    public function resolve(): mixed
    {
        return $this->source;
    }

    /**
     * Lets the instance go straight into json_encode().
     */
    public function jsonSerialize(): array
    {
        return $this->to_array();
    }

    /**
     * Turns the to_array() result into JSON (UTF-8, unescaped).
     */
    public function to_json(int $flags = 0): string
    {
        return json_encode($this->to_array(), $flags | JSON_UNESCAPED_UNICODE);
    }
}
