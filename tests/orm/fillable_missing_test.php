<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\model;
use MUCRM\Tests\support\any_database;
use PHPUnit\Framework\TestCase;

/** Model sem $fillable: em modo debug o create() diz o que falta, em vez de gravar uma linha vazia. */
class fillable_missing_test extends TestCase
{
    use any_database;

    protected function setUp(): void
    {
        $this->open('fake', 'fillable');
    }

    protected function tearDown(): void
    {
        model::strict_mode(false);
    }

    public function test_strict_mode_says_what_is_missing(): void
    {
        model::strict_mode();

        $this->expectExceptionMessage('defina o $fillable em ' . fm_customer::class);
        new fm_customer(['name' => 'Ana']);
    }

    public function test_production_still_ignores_the_field(): void
    {
        model::strict_mode(false);

        $this->assertNull((new fm_customer(['name' => 'Ana']))->name);
    }
}

class fm_customer extends model
{
    protected string $table = 'fm_customers';
}
