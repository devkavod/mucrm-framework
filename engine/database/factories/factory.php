<?php

namespace MUCRM\engine\database\factories;

use MUCRM\engine\core\kernel;
use MUCRM\engine\eloquent\model;

/**
 * Factory de model: monta registros com dados falsos para testes e seeders.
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
 *       // Estado com nome: customer::factory()->inactive()->create()
 *       public function inactive(): static
 *       {
 *           return $this->state(['active' => false]);
 *       }
 *   }
 *
 *   customer::factory()->create();                       // um, gravado
 *   customer::factory()->count(10)->create();            // lista com dez
 *   customer::factory()->make(['name' => 'Padaria Sol']); // sem gravar
 *
 * Cada método (count, state, sequence...) devolve uma cópia: a factory de origem não muda.
 */
abstract class factory
{
    /** @var class-string<model> Model que a factory monta. */
    protected string $model;

    /** Dados falsos (nomes, CNPJ, valores...). */
    protected fake $fake;

    /** null: um model; número: uma lista. */
    private ?int $count = null;

    /** @var list<array<string, mixed>|callable> */
    private array $states = [];

    /** @var list<array<string, mixed>> */
    private array $sequence = [];

    /** @var list<callable> */
    private array $afterMaking = [];

    /** @var list<callable> */
    private array $afterCreating = [];

    final public function __construct()
    {
        $this->fake = new fake();
    }

    /** Uma factory nova. */
    public static function new(): static
    {
        return new static();
    }

    /**
     * Atributos de um registro, antes dos estados.
     *
     * @return array<string, mixed>
     */
    abstract public function definition(): array;

    /** Quantos registros: make() e create() passam a devolver uma lista. */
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
     * Atributos por cima da definição. Com função, ela recebe os atributos montados
     * até aqui e devolve os que mudam.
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
     * Alterna os atributos a cada registro da lista (o 1º usa o 1º, o 2º o 2º...).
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

    /** Função chamada com cada model montado (antes de gravar). */
    public function after_making(callable $callback): static
    {
        $clone                = clone $this;
        $clone->afterMaking[] = $callback;

        return $clone;
    }

    /** Função chamada com cada model depois de gravado (itens de um pedido, por exemplo). */
    public function after_creating(callable $callback): static
    {
        $clone                  = clone $this;
        $clone->afterCreating[] = $callback;

        return $clone;
    }

    /**
     * Só os atributos (sem model), com estados e sequência aplicados.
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
     * Monta sem gravar.
     *
     * @param array<string, mixed> $attributes Valores fixos, por cima de tudo.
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
     * Monta e grava.
     *
     * @param array<string, mixed> $attributes Valores fixos, por cima de tudo.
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

    /** Classe do model desta factory. */
    public function model_class(): string
    {
        if (!isset($this->model) || !is_subclass_of($this->model, model::class)) {
            throw new \LogicException(static::class . ': defina protected string $model = cliente::class;');
        }

        return $this->model;
    }

    // ─── Onde a factory do model mora ────────────────────────────────────────

    /**
     * Factory do model, pelo nome:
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
     * MUCRM\database\factories\x → database/factories/x.php. O autoload do Composer do
     * projeto aponta MUCRM\ para app/; as factories ficam fora, junto das migrations.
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

    // ─── Montagem ────────────────────────────────────────────────────────────

    /**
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

        // Valor que é outra factory: cria o registro e usa a chave (o cliente do pedido).
        // Valor que é função: calculado com os outros atributos já prontos.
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

    /** @param array<string, mixed> $attributes */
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

    /** @param array<string, mixed> $attributes */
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
