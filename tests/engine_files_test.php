<?php

namespace MUCRM\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Integridade dos arquivos de engine/: PHP válido, sem caracteres de controle
 * (ex.: um "\e" ou "\r" gravado por engano) e cada classe no caminho PSR-4 exato,
 * com a mesma caixa: no Linux o autoload do Composer diferencia maiúsculas.
 */
class engine_files_test extends TestCase
{
    private static function engine_path(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'engine';
    }

    /** @return array<string, array{string}> */
    public static function engine_files(): array
    {
        $root  = self::engine_path();
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative         = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $files[$relative] = [$relative];
        }

        ksort($files);

        return $files;
    }

    #[DataProvider('engine_files')]
    public function test_file_has_no_control_characters(string $relative): void
    {
        $source = (string) file_get_contents(self::engine_path() . '/' . $relative);

        $this->assertDoesNotMatchRegularExpression(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\r(?!\n)/',
            $source,
            "Caractere de controle inesperado em engine/{$relative}."
        );
    }

    #[DataProvider('engine_files')]
    public function test_file_parses(string $relative): void
    {
        $source = (string) file_get_contents(self::engine_path() . '/' . $relative);

        try {
            token_get_all($source, TOKEN_PARSE);
        } catch (\ParseError $e) {
            $this->fail("Erro de sintaxe em engine/{$relative}:{$e->getLine()}: {$e->getMessage()}");
        }

        $this->addToAssertionCount(1);
    }

    #[DataProvider('engine_files')]
    public function test_class_matches_psr4_path(string $relative): void
    {
        $declared = self::declared_type((string) file_get_contents(self::engine_path() . '/' . $relative));

        if ($declared === null) {
            $this->addToAssertionCount(1);

            return;
        }

        $expected = 'MUCRM\\engine\\' . str_replace('/', '\\', substr($relative, 0, -4));

        $this->assertSame($expected, $declared, "Classe fora do caminho PSR-4 em engine/{$relative}.");
    }

    /**
     * Nome completo da primeira classe, interface, trait ou enum nomeada do arquivo.
     */
    private static function declared_type(string $source): ?string
    {
        $tokens    = token_get_all($source);
        $namespace = '';
        $count     = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = '';

                for ($j = $i + 1; $j < $count && $tokens[$j] !== ';' && $tokens[$j] !== '{'; $j++) {
                    if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_NAME_QUALIFIED, T_STRING], true)) {
                        $namespace .= $tokens[$j][1];
                    }
                }

                continue;
            }

            if (!in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                continue;
            }

            // Ignora Foo::class e classes anônimas (new class).
            $previous = $i - 1;

            while ($previous >= 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_WHITESPACE) {
                $previous--;
            }

            if ($previous >= 0 && is_array($tokens[$previous]) && in_array($tokens[$previous][0], [T_DOUBLE_COLON, T_NEW], true)) {
                continue;
            }

            for ($j = $i + 1; $j < $count; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    return ltrim($namespace . '\\' . $tokens[$j][1], '\\');
                }

                if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    continue;
                }

                break;
            }
        }

        return null;
    }
}
