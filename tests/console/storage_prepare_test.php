<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\storage_prepare_command;

/**
 * storage:prepare: cria as pastas de storage e aplica 775 nas pastas e 664 nos arquivos.
 */
class storage_prepare_test extends console_case
{
    /** @return array{0: int, 1: string} */
    private function prepare(string ...$args): array
    {
        return $this->run_command(storage_prepare_command::class, 'storage:prepare', ...$args);
    }

    public function test_creates_the_directories_the_engine_writes(): void
    {
        [$code, $output] = $this->prepare();

        $this->assertSame(0, $code, $output);
        $this->assertStringStartsWith('storage ready:', $output);

        foreach (['storage/app', 'storage/framework', 'storage/framework/cache', 'storage/logs'] as $directory) {
            $this->assertDirectoryExists(base_path($directory));
        }
    }

    public function test_applies_775_to_directories_and_664_to_files(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('No Windows o chmod só controla o "somente leitura".');
        }

        $this->put('storage/logs/app.log', "linha\n");
        $this->put('storage/framework/cache/item.cache', 'x');
        mkdir(base_path('storage/framework/sessions'), 0700);
        chmod(base_path('storage/logs/app.log'), 0600);

        [$code, $output] = $this->prepare();

        $this->assertSame(0, $code, $output);

        $mode = static fn (string $path): string => substr(sprintf('%o', fileperms(base_path($path))), -3);

        $this->assertSame('775', $mode('storage'));
        $this->assertSame('775', $mode('storage/framework'));
        $this->assertSame('775', $mode('storage/framework/sessions'));
        $this->assertSame('664', $mode('storage/logs/app.log'));
        $this->assertSame('664', $mode('storage/framework/cache/item.cache'));
    }

    public function test_does_not_touch_other_folders(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('No Windows o chmod só controla o "somente leitura".');
        }

        $this->put('config/storage_test.php', '<?php return [];');
        chmod(base_path('config/storage_test.php'), 0644);

        $this->prepare();

        $this->assertSame('644', substr(sprintf('%o', fileperms(base_path('config/storage_test.php'))), -3));
    }

    public function test_rejects_unknown_options(): void
    {
        [$code, $output] = $this->prepare('--force');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage: php mucrm storage:prepare', $output);
    }
}
