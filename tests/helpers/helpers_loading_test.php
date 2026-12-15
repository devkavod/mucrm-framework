<?php

namespace MUCRM\Tests\helpers;

use MUCRM\engine\core\kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionFunction;

/**
 * Carregamento automático e ausência de conflitos com funções nativas.
 */
class helpers_loading_test extends TestCase
{
    /**
     * helpers.php do engine carregado pelo autoload: app/engine (pasta) ou
     * vendor/devkavod/mucrm-framework/engine (pacote Composer).
     */
    private static function engine_helpers_file(): string
    {
        $engine = dirname((new ReflectionClass(kernel::class))->getFileName(), 2);

        return str_replace('\\', '/', $engine . '/core/helpers.php');
    }

    public static function helpers(): array
    {
        $names = [
            'now', 'today', 'yesterday', 'tomorrow', 'timestamp', 'carbon', 'diff_for_humans', 'format_date', 'current_time',
            'str', 'slug', 'camel', 'snake', 'studly', 'kebab', 'limit', 'excerpt', 'words', 'uuid', 'ulid',
            'collect', 'array_get', 'array_set', 'array_has', 'array_except', 'array_only', 'array_flatten', 'array_first', 'array_last',
            'app', 'base_path', 'public_path', 'storage_path', 'resource_path', 'is_local', 'is_production', 'is_debug',
            'current_url', 'previous_url', 'intended_url', 'query_string',
            'bcrypt', 'hash_check', 'encrypt', 'decrypt', 'csrf_field', 'random',
            'session', 'request', 'old', 'input', 'cookie', 'flash',
            'blank', 'filled', 'optional', 'value', 'tap', 'class_names', 'filled_any', 'filled_all',
            'dump', 'dd', 'request_id', '__', 'trans', 'trans_choice', 'logger', 'info', 'report', 'ray',
        ];

        return array_combine($names, array_map(static fn ($name) => [$name], $names));
    }

    #[DataProvider('helpers')]
    public function test_helper_is_loaded(string $name): void
    {
        $this->assertTrue(function_exists($name), "Helper {$name}() não foi carregado.");
    }

    public function test_engine_helpers_file_is_the_one_loaded_by_runtime(): void
    {
        $file = str_replace('\\', '/', (new ReflectionFunction('now'))->getFileName());

        $this->assertSame(self::engine_helpers_file(), $file);
    }

    public function test_native_php_functions_are_untouched(): void
    {
        foreach (['date', 'time'] as $native) {
            $this->assertTrue((new ReflectionFunction($native))->isInternal(), "{$native}() deveria continuar nativa.");
        }

        $this->assertSame(date('Y'), (string) now()->format('Y'));
    }

    public function test_existing_helpers_are_preserved(): void
    {
        // dump()/dd() continuam vindo do symfony/var-dumper.
        $this->assertStringContainsString('var-dumper', str_replace('\\', '/', (new ReflectionFunction('dump'))->getFileName()));

        // array_first/array_last: no PHP 8.5+ a versão nativa prevalece.
        $reflection = new ReflectionFunction('array_first');

        if (PHP_VERSION_ID >= 80500) {
            $this->assertTrue($reflection->isInternal());
        } else {
            $this->assertFalse($reflection->isInternal());
        }
    }

    public function test_reloading_helpers_file_does_not_redeclare(): void
    {
        require self::engine_helpers_file();

        $this->assertTrue(function_exists('now'));
    }
}
