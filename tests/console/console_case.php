<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\output;
use MUCRM\Tests\inertia\inertia_case;

/**
 * Base dos testes dos geradores e do publish: roda um comando e, no fim, apaga tudo o
 * que ele criou na raiz temporária do projeto (arquivos e pastas novas).
 */
abstract class console_case extends inertia_case
{
    /** @var array<string, true> */
    private array $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = array_fill_keys($this->tree(), true);
    }

    protected function tearDown(): void
    {
        $new = array_diff($this->tree(), array_keys($this->before));
        rsort($new); // filhos antes das pastas

        foreach ($new as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * @param class-string $command
     * @return array{0: int, 1: string} [código de saída, saída]
     */
    protected function run_command(string $command, string $name, string ...$args): array
    {
        $out  = output::buffer();
        $code = (new $command())->handle(['mucrm', $name, ...$args], $out);

        return [$code, implode("\n", array_column($out->lines(), 'text'))];
    }

    /** Grava um arquivo na raiz temporária (apagado no tearDown se for novo). */
    protected function put(string $relative, string $contents): void
    {
        $path = base_path($relative);

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    protected function read(string $relative): string
    {
        $this->assertFileExists(base_path($relative));

        return (string) file_get_contents(base_path($relative));
    }

    /** @return list<string> */
    private function tree(): array
    {
        $root = base_path();

        if (!is_dir($root)) {
            return [];
        }

        $paths    = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $paths[] = str_replace('\\', '/', $item->getPathname());
        }

        return $paths;
    }
}
