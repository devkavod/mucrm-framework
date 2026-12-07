<?php

namespace MUCRM\Tests\helpers;

use ArrayObject;
use MUCRM\engine\eloquent\relations\collection;
use PHPUnit\Framework\TestCase;

class array_helpers_test extends TestCase
{
    private array $data = [
        'user'  => ['name' => 'MagoX', 'guild' => ['name' => 'MUCRM', 'score' => 0]],
        'coins' => null,
        'a.b'   => 'chave com ponto',
    ];

    public function test_collect(): void
    {
        $this->assertInstanceOf(collection::class, collect([1, 2]));
        $this->assertSame([1, 2], collect([1, 2])->get_items());
    }

    public function test_array_get(): void
    {
        $this->assertSame('MUCRM', array_get($this->data, 'user.guild.name'));
        $this->assertSame(0, array_get($this->data, 'user.guild.score'));
        $this->assertNull(array_get($this->data, 'coins', 'padrão'), 'Chave existente com null não usa o padrão.');
        $this->assertSame('chave com ponto', array_get($this->data, 'a.b'));
        $this->assertSame('padrão', array_get($this->data, 'user.missing', 'padrão'));
        $this->assertSame('lazy', array_get($this->data, 'x', fn () => 'lazy'));
        $this->assertSame($this->data, array_get($this->data, null));
        $this->assertSame('MagoX', array_get(new ArrayObject(['user' => ['name' => 'MagoX']]), 'user.name'));
        $this->assertSame('padrão', array_get(null, 'a', 'padrão'));
    }

    public function test_array_set(): void
    {
        $data   = ['user' => ['name' => 'A']];
        $result = array_set($data, 'user.guild.name', 'MUCRM');

        $this->assertSame('MUCRM', $data['user']['guild']['name']);
        $this->assertSame($data, $result);

        array_set($data, 'user.name', 'B');
        $this->assertSame('B', $data['user']['name']);

        $scalar = ['x' => 1];
        array_set($scalar, 'x.y', 2);
        $this->assertSame(['x' => ['y' => 2]], $scalar);
    }

    public function test_array_has(): void
    {
        $this->assertTrue(array_has($this->data, 'user.guild.name'));
        $this->assertTrue(array_has($this->data, ['user.name', 'coins']));
        $this->assertFalse(array_has($this->data, ['user.name', 'user.level']));
        $this->assertFalse(array_has($this->data, []));
        $this->assertFalse(array_has('texto', 'a'));
    }

    public function test_array_except_and_only(): void
    {
        $this->assertSame(['coins' => null, 'a.b' => 'chave com ponto'], array_except($this->data, 'user'));
        $this->assertSame(['name' => 'MagoX', 'guild' => ['name' => 'MUCRM']], array_except($this->data, ['user.guild.score', 'coins', 'a.b', 'nada.aqui'])['user']);
        $this->assertSame(['coins' => null], array_only($this->data, ['coins', 'inexistente']));
    }

    public function test_array_flatten(): void
    {
        $nested = [1, [2, [3, [4]]], 'x'];

        $this->assertSame([1, 2, 3, 4, 'x'], array_flatten($nested));
        $this->assertSame([1, 2, [3, [4]], 'x'], array_flatten($nested, 1));
        $this->assertSame([], array_flatten([]));
    }

    public function test_array_first_and_last(): void
    {
        $values = [10, 20, 30, 40];

        $this->assertSame(10, array_first($values));
        $this->assertSame(40, array_last($values));
        $this->assertNull(array_first([]));
        $this->assertNull(array_last([]));

        // Chaves não numéricas: o primeiro e o último na ordem do array (como o nativo do PHP 8.5).
        $this->assertSame('a', array_first(['x' => 'a', 'y' => 'b']));
        $this->assertSame('b', array_last(['x' => 'a', 'y' => 'b']));

        // Com callback, pela collection.
        $this->assertSame(30, collect($values)->first(fn ($value) => $value > 25));
        $this->assertSame(20, collect($values)->last(fn ($value) => $value < 25));
    }
}
