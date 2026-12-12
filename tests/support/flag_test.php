<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\cache\file_cache;
use MUCRM\engine\core\container;
use MUCRM\engine\support\flag;
use PHPUnit\Framework\TestCase;

/**
 * Flags: padrão do app, override no store, fração estável por chave.
 */
class flag_test extends TestCase
{
    private flag $flags;

    private file_cache $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new file_cache('phpunit_flags');
        $this->flags = new flag($this->store);
        container::set('flag', $this->flags);
    }

    protected function tearDown(): void
    {
        foreach (['checkout_v2', 'dash', 'pct', 'force_on', 'force_off'] as $name) {
            $this->flags->forget($name);
        }
        parent::tearDown();
    }

    public function test_undefined_flag_is_off(): void
    {
        $this->assertFalse(flag('inexistente_' . uniqid()));
    }

    public function test_define_default_without_store(): void
    {
        $this->flags->define('checkout_v2', true);

        $this->assertTrue(flag('checkout_v2'));

        $this->flags->define('checkout_v2', false);
        $this->assertFalse(flag('checkout_v2'));
    }

    public function test_activate_overrides_without_restart(): void
    {
        $this->flags->define('force_on', false);
        $this->assertFalse(flag('force_on'));

        $this->flags->activate('force_on');
        $this->assertTrue(flag('force_on'));

        $this->flags->deactivate('force_on');
        $this->assertFalse(flag('force_on'));

        $this->flags->forget('force_on');
        $this->assertFalse(flag('force_on'));
    }

    public function test_ratio_is_stable_for_same_key(): void
    {
        $this->flags->define('pct', ['default' => false, 'ratio' => 0.5]);

        $a = flag('pct', 'user-42');
        $b = flag('pct', 'user-42');
        $c = flag('pct', 'user-99');

        $this->assertSame($a, $b);

        // Com ratio 0.5, chaves diferentes podem divergir; o bucket garante determinismo.
        $this->assertSame(
            $this->flags->bucket('pct', 'user-42') < 50.0,
            $a
        );
        $this->assertSame(
            $this->flags->bucket('pct', 'user-99') < 50.0,
            $c
        );
    }

    public function test_store_ratio_overrides_definition(): void
    {
        $this->flags->define('dash', ['default' => false, 'ratio' => 0.0]);
        $this->assertFalse(flag('dash', 'u1'));

        $this->flags->ratio('dash', 1.0);
        $this->assertTrue(flag('dash', 'u1'));
        $this->assertTrue(flag('dash', 'qualquer'));
    }

    public function test_app_flag_is_same_instance(): void
    {
        $this->assertSame($this->flags, container::get('flag'));
        $this->assertSame($this->flags, app('flag'));
    }
}
