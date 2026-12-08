<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\http\data;
use PHPUnit\Framework\TestCase;

class dv_product_data extends data
{
    /** Regras vistas na última chamada (para conferir o $this->id). */
    public static array $lastRules = [];

    public function rules(): array
    {
        return static::$lastRules = [
            'name'  => 'required|max:120',
            'price' => 'required|numeric',
            'slug'  => "required|unique:products,slug,{$this->id}",
        ];
    }

    public function to_array(): array
    {
        return ['name' => $this->name];
    }
}

class dv_plain_data extends data
{
}

/**
 * rules()/authorize()/validate() nos data objects.
 */
class data_validation_test extends TestCase
{
    private \ReflectionProperty $input;
    private mixed $original;

    protected function setUp(): void
    {
        $this->input    = new \ReflectionProperty(\MUCRM\engine\support\request::class, 'data');
        $this->original = $this->input->getValue(request());
    }

    protected function tearDown(): void
    {
        $this->input->setValue(request(), $this->original);
    }

    public function test_validate_returns_only_the_fields_of_the_rules(): void
    {
        // Sem a regra unique (precisa de banco): data só com name e price.
        $data = new class (null) extends data {
            public function rules(): array
            {
                return ['name' => 'required|max:120', 'price' => 'required|numeric'];
            }
        };

        $this->input->setValue(request(), ['name' => 'Mesa', 'price' => '100', 'role' => 'admin']);

        $this->assertSame(['name' => 'Mesa', 'price' => '100'], $data::validate());
    }

    public function test_rules_see_the_item_being_edited(): void
    {
        (new dv_product_data((object) ['id' => 7]))->rules();
        $this->assertSame('required|unique:products,slug,7', dv_product_data::$lastRules['slug']);

        (new dv_product_data(null))->rules();
        $this->assertSame('required|unique:products,slug,', dv_product_data::$lastRules['slug']);
    }

    public function test_defaults(): void
    {
        $data = dv_plain_data::make(['id' => 1, 'name' => 'Mesa']);

        $this->assertTrue($data->authorize());
        $this->assertSame([], $data->rules());
        $this->assertSame([], $data->messages());
        $this->assertSame(['id' => 1, 'name' => 'Mesa'], $data->to_array(), 'Sem to_array() próprio, devolve o item.');
        $this->assertSame(['a' => 1], dv_plain_data::make((object) ['a' => 1])->to_array());
    }

    public function test_output_still_works(): void
    {
        $this->assertSame([['name' => 'A'], ['name' => 'B']], dv_product_data::collection([['name' => 'A'], ['name' => 'B']]));
    }
}
