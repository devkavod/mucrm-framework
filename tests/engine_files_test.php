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

    /**
     * O composer.json pede PHP ^8.1: nada do que só existe a partir do 8.2 (tipos true,
     * false e null sozinhos, Random\Randomizer, readonly class, tipos DNF).
     */
    #[DataProvider('engine_files')]
    public function test_file_runs_on_php_81(string $relative): void
    {
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents(self::engine_path() . '/' . $relative)),
            // Só o código: comentários podem falar de qualquer coisa.
            static fn ($token) => !is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
        ));

        $code = implode('', array_map(static fn ($token) => is_array($token) ? $token[1] : $token, $tokens));

        $this->assertDoesNotMatchRegularExpression('/\bRandom\\\\(Randomizer|Engine)\b/', $code, "engine/{$relative}: Random\\Randomizer é do PHP 8.2.");
        $this->assertDoesNotMatchRegularExpression('/\breadonly\s+(final\s+|abstract\s+)?class\b/i', $code, "engine/{$relative}: readonly class é do PHP 8.2.");

        foreach (self::signatures($tokens) as $signature) {
            // Os tipos, sem os valores padrão (um "= true" não é tipo).
            $types = (string) preg_replace('/=\s*(\[[^\]]*\]|[^,()]+(\([^)]*\))?)/', '', $signature);

            $this->assertDoesNotMatchRegularExpression('/\btrue\b/i', $types, "engine/{$relative}: o tipo true é do PHP 8.2 em [{$signature}].");
            $this->assertDoesNotMatchRegularExpression('/\)\s*:\s*\??\s*(false|null)\s*$/i', $types, "engine/{$relative}: false ou null sozinho como retorno é do PHP 8.2 em [{$signature}].");
            $this->assertDoesNotMatchRegularExpression('/[(,]\s*\??(false|null)\s+&?\.{0,3}\$/i', $types, "engine/{$relative}: false ou null sozinho como tipo é do PHP 8.2 em [{$signature}].");
            $this->assertDoesNotMatchRegularExpression('/\(\s*\\\\?[A-Za-z_][\w\\\\]*\s*&/', preg_replace('/^[^(]*\(/', '', $types), "engine/{$relative}: tipo DNF é do PHP 8.2 em [{$signature}].");
        }
    }

    /**
     * Assinaturas das funções do arquivo: de "function"/"fn" até o "{", ";" ou "=>".
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<string>
     */
    private static function signatures(array $tokens): array
    {
        $signatures = [];
        $count      = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_FUNCTION, T_FN], true)) {
                continue;
            }

            $text  = '';
            $depth = 0;

            for ($j = $i + 1; $j < $count; $j++) {
                $token = $tokens[$j];
                $value = is_array($token) ? $token[1] : $token;

                if ($depth === 0 && ($value === '{' || $value === ';' || (is_array($token) && $token[0] === T_DOUBLE_ARROW))) {
                    break;
                }

                $depth += $value === '(' ? 1 : ($value === ')' ? -1 : 0);
                $text  .= $value;
            }

            $signatures[] = trim((string) preg_replace('/\s+/', ' ', $text));
        }

        return $signatures;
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
