<?php

namespace MUCRM\Tests\helpers;

use ArrayObject;
use MUCRM\engine\support\log_writer;
use MUCRM\engine\support\optional;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class utility_debug_helpers_test extends TestCase
{
    public function test_blank_and_filled(): void
    {
        foreach ([null, '', '   ', [], new ArrayObject([])] as $value) {
            $this->assertTrue(blank($value));
            $this->assertFalse(filled($value));
        }

        foreach ([0, '0', 0.0, false, true, 'a', [0], new ArrayObject([1]), str('x')] as $value) {
            $this->assertFalse(blank($value));
            $this->assertTrue(filled($value));
        }

        $this->assertTrue(blank(str('  ')));
    }

    public function test_filled_any_and_all(): void
    {
        $this->assertTrue(filled_any(null, '', 'x'));
        $this->assertFalse(filled_any(null, '  ', []));
        $this->assertFalse(filled_any());

        $this->assertTrue(filled_all('a', 0, false));
        $this->assertFalse(filled_all('a', null));
        $this->assertFalse(filled_all());
    }

    public function test_optional(): void
    {
        $user = (object) ['name' => 'MariaLima', 'company' => null];

        $this->assertSame('MariaLima', optional($user)->name);
        $this->assertNull(optional(null)->name);
        $this->assertNull(optional($user)->inexistente);
        $this->assertNull(optional(null)->qualquer_metodo());
        $this->assertSame('MUCRM', optional(['company' => 'MUCRM'])['company']);
        $this->assertNull(optional(null)['company']);
        $this->assertFalse(isset(optional(null)->name));
        $this->assertInstanceOf(optional::class, optional(null));

        $this->assertSame('MARIALIMA', optional('marialima', fn ($value) => strtoupper($value)));
        $this->assertNull(optional(null, fn ($value) => strtoupper($value)));
    }

    public function test_value_and_tap(): void
    {
        $this->assertSame(5, value(5));
        $this->assertSame(7, value(fn ($a, $b) => $a + $b, 3, 4));

        $seen   = null;
        $object = (object) ['n' => 1];
        $result = tap($object, function ($o) use (&$seen) {
            $seen = $o->n;
            $o->n = 2;
        });

        $this->assertSame($object, $result);
        $this->assertSame(1, $seen);
        $this->assertSame(2, $object->n);
        $this->assertSame('x', tap('x'));
    }

    public function test_class_names(): void
    {
        $this->assertSame('btn btn-primary', class_names('btn', ['btn-primary' => true, 'hidden' => false]));
        $this->assertSame('a b c', class_names(['a', 'b' => 1], 'c', null, '', ['a']));
        $this->assertSame('', class_names());
    }

    public function test_logger_info_and_report_write_to_log(): void
    {
        $file   = storage_path('logs/mucrm.log');
        $backup = is_file($file) ? file_get_contents($file) : null;
        $marker = 'phpunit-' . uniqid();

        try {
            $this->assertInstanceOf(log_writer::class, logger());

            logger("{$marker} debug", ['k' => 1]);
            info("{$marker} info");
            report(new RuntimeException("{$marker} exceção"));
            report("{$marker} texto", ['ctx' => true]);

            $content = (string) file_get_contents($file);

            $this->assertStringContainsString("{$marker} debug", $content);
            $this->assertStringContainsString("{$marker} info", $content);
            $this->assertStringContainsString("{$marker} exceção", $content);
            $this->assertStringContainsString('RuntimeException', $content);
            $this->assertStringContainsString("{$marker} texto", $content);
        } finally {
            // Restaura o log original para não poluir o projeto.
            if ($backup === null) {
                @unlink($file);
            } else {
                file_put_contents($file, $backup);
            }
        }
    }

    public function test_ray_is_optional(): void
    {
        if (class_exists(\Spatie\Ray\Ray::class)) {
            $this->markTestSkipped('spatie/ray instalado: integração real ativa.');
        }

        $this->assertNull(ray('qualquer coisa'));
    }
}
