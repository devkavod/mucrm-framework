<?php

namespace MUCRM\engine\database\factories;

use MUCRM\engine\core\kernel;
use MUCRM\engine\eloquent\model;

/**
 * Model factory: creates records with made-up data for tests and seeders.
 *
 *   // database/factories/customer_factory.php
 *   class customer_factory extends factory
 *   {
 *       protected string $model = customer::class;
 *
 *       public function definition(): array
 *       {
 *           return [
 *               'name'   => $this->fake->company(),
 *               'cnpj'   => $this->fake->cnpj(),
 *               'email'  => $this->fake->email(),
 *               'active' => true,
 *           ];
 *       }
 *
 *       // Named state: customer::factory()->inactive()->create()
 *       public function inactive(): static
 *       {
 *           return $this->state(['active' => false]);
 *       }
 *   }
 *
 *   customer::factory()->create();                       // one, saved
 *   customer::factory()->count(10)->create();            // a list of ten
 *   customer::factory()->make(['name' => 'Padaria Sol']); // not saved
 *
 * Each method (count, state, sequence...) returns a copy: the original factory does not change.
 */
abstract class factory
{
    /** @var class-string<model> Model this factory builds. */
    protected string $model;

    /** Fake data (names, CNPJ, amounts...). */
    protected fake $fake;

    /** null: a single model; a number: a list with that many. */
    private ?int $count = null;

    /** @var list<array<string, mixed>|callable> Changes from state(), in the order they were called. */
    private array $states = [];

    /** @var list<array<string, mixed>> Sets of attributes from sequence(). */
    private array $sequence = [];

    /** @var list<callable> Functions from after_making(). */
    private array $afterMaking = [];

    /** @var list<callable> Functions from after_creating(). */
    private array $afterCreating = [];

    final public function __construct()
    {
        $this->fake = new fake();
    }

    /** Creates the factory. */
    public static function new(): static
    {
        return new static();
    }

    /**
     * Attributes of one record, before state() and sequence() change them.
     *
     * @return array<string, mixed>
     */
    abstract public function definition(): array;

    /** How many records: make() and create() then return a list. */
    public function count(int $count): static
    {
        if ($count < 0) {
            throw new \InvalidArgumentException('count() precisa de um número maior ou igual a zero.');
        }

        $clone        = clone $this;
        $clone->count = $count;

        return $clone;
    }

    /**
     * Changes some attributes of the definition. A function receives the
     * attributes ready so far and returns only the ones that change.
     *
     *   ->state(['active' => false])
     *   ->state(fn (array $attributes) => ['email' => strtolower($attributes['email'])])
     *
     * @param array<string, mixed>|callable(array<string, mixed>): array<string, mixed> $state
     */
    public function state(array|callable $state): static
    {
        $clone           = clone $this;
        $clone->states[] = $state;

        return $clone;
    }

    /**
     * Uses one set of attributes for each record, in turns (1st record, 1st set; 2nd, 2nd...).
     *
     *   ->count(4)->sequence(['status' => 'aberto'], ['status' => 'pago'])
     *
     * @param array<string, mixed> ...$states
     */
    public function sequence(array ...$states): static
    {
        $clone           = clone $this;
        $clone->sequence = array_values($states);

        return $clone;
    }

    /** Function called with each built model (before it is saved). */
    public function after_making(callable $callback): static
    {
        $clone                = clone $this;
        $clone->afterMaking[] = $callback;

        return $clone;
    }

    /** Function called with each model after it is saved (line items of an order, for example). */
    public function after_creating(callable $callback): static
    {
        $clone                  = clone $this;
        $clone->afterCreating[] = $callback;

        return $clone;
    }

    /**
     * Just the attributes (no model), with states and sequence applied.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>|list<array<string, mixed>>
     */
    public function raw(array $attributes = []): array
    {
        if ($this->count === null) {
            return $this->attributes(0, $attributes);
        }

        $rows = [];

        for ($i = 0; $i < $this->count; $i++) {
            $rows[] = $this->attributes($i, $attributes);
        }

        return $rows;
    }

    /**
     * Builds without saving.
     *
     * @param array<string, mixed> $attributes Fixed values; they win over all the others.
     * @return model|list<model>
     */
    public function make(array $attributes = []): model|array
    {
        if ($this->count === null) {
            return $this->make_one(0, $attributes);
        }

        $models = [];

        for ($i = 0; $i < $this->count; $i++) {
            $models[] = $this->make_one($i, $attributes);
        }

        return $models;
    }

    /**
     * Builds and saves.
     *
     * @param array<string, mixed> $attributes Fixed values; they win over all the others.
     * @return model|list<model>
     */
    public function create(array $attributes = []): model|array
    {
        if ($this->count === null) {
            return $this->create_one(0, $attributes);
        }

        $models = [];

        for ($i = 0; $i < $this->count; $i++) {
            $models[] = $this->create_one($i, $attributes);
        }

        return $models;
    }

    /** Model class of this factory. */
    public function model_class(): string
    {
        if (!isset($this->model) || !is_subclass_of($this->model, model::class)) {
            throw new \LogicException(static::class . ': defina protected string $model = cliente::class;');
        }

        return $this->model;
    }

    // Where the model's factory lives

    /**
     * Finds the model's factory by the class name:
     *   MUCRM\shared\models\customer        → database/factories/customer_factory.php
     *   MUCRM\modules\vendas\models\order   → app/modules/vendas/factories/order_factory.php
     *
     * @param class-string<model> $modelClass
     */
    public static function for_model(string $modelClass): self
    {
        self::register_autoload();

        $base = substr($modelClass, (int) strrpos($modelClass, '\\') + 1);

        $candidates = [];

        if (preg_match('/^MUCRM\\\\modules\\\\([^\\\\]+)\\\\/', $modelClass, $module)) {
            $candidates[] = 'MUCRM\\modules\\' . $module[1] . '\\factories\\' . $base . '_factory';
        }

        $candidates[] = 'MUCRM\\database\\factories\\' . $base . '_factory';

        foreach ($candidates as $class) {
            if (class_exists($class) && is_subclass_of($class, self::class)) {
                return new $class();
            }
        }

        throw new \LogicException(
            "Factory de [{$modelClass}] não encontrada. Crie com: php mucrm make:factory {$base}"
            . " (ou defina protected static ?string \$factory no model)."
        );
    }

    /**
     * Teaches PHP to load MUCRM\database\factories\x from database/factories/x.php. Composer
     * only looks for MUCRM\ inside app/, and the factories are outside it, next to the migrations.
     */
    public static function register_autoload(): void
    {
        static $registered = false;

        if ($registered) {
            return;
        }

        $registered = true;

        spl_autoload_register(static function (string $class): void {
            $prefix = 'MUCRM\\database\\factories\\';

            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $file = kernel::base_path('database/factories/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php');

            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    // Building

    /**
     * The attributes of one record, with everything applied: definition, state, sequence and fixed values.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function attributes(int $index, array $attributes): array
    {
        $values = $this->definition();

        foreach ($this->states as $state) {
            $values = array_merge($values, is_callable($state) ? (array) $state($values) : $state);
        }

        if ($this->sequence !== []) {
            $values = array_merge($values, $this->sequence[$index % count($this->sequence)]);
        }

        $values = array_merge($values, $attributes);

        // When the value is another factory, create that record and use its key (the order's customer).
        // When it is a function, call it with the other attributes, which are ready by now.
        foreach ($values as $key => $value) {
            if ($value instanceof self) {
                $related      = $value->count === null ? $value->create() : $value->count(1)->create()[0];
                $values[$key] = $related->{$related->get_key_name()};
            }
        }

        foreach ($values as $key => $value) {
            if ($value instanceof \Closure) {
                $values[$key] = $value($values);
            }
        }

        return $values;
    }

    /**
     * Builds one model without saving it.
     *
     * @param array<string, mixed> $attributes
     */
    private function make_one(int $index, array $attributes): model
    {
        $class = $this->model_class();

        /** @var model $model */
        $model = new $class();
        $model->force_fill($this->attributes($index, $attributes));

        foreach ($this->afterMaking as $callback) {
            $callback($model);
        }

        return $model;
    }

    /**
     * Builds and saves one model.
     *
     * @param array<string, mixed> $attributes
     */
    private function create_one(int $index, array $attributes): model
    {
        $model = $this->make_one($index, $attributes);

        if (!$model->save()) {
            throw new \RuntimeException('A factory ' . static::class . ' não conseguiu gravar o registro.');
        }

        foreach ($this->afterCreating as $callback) {
            $callback($model);
        }

        return $model;
    }
}
