<?php

namespace MUCRM\engine\console;

/**
 * Utilitários compartilhados pelos comandos make:*.
 */
final class scaffolding
{
    /**
     * UserData / user-data / user_data → user_data
     */
    public static function snake(string $name): string
    {
        $name = trim(str_replace(['\\', '/', '-'], ['_', '_', '_'], $name));
        $name = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name) ?? $name;
        $name = strtolower($name);
        $name = preg_replace('/_+/', '_', $name) ?? $name;

        return trim($name, '_');
    }

    /**
     * Garante sufixo (_handler, _job, _data…).
     */
    public static function ensure_suffix(string $snake, string $suffix): string
    {
        $suffix = ltrim($suffix, '_');

        if ($snake === '' || str_ends_with($snake, '_' . $suffix) || $snake === $suffix) {
            return $snake;
        }

        return $snake . '_' . $suffix;
    }

    /**
     * Plural simples para nome de tabela.
     */
    public static function pluralize(string $snake): string
    {
        if ($snake === '') {
            return $snake;
        }

        if (str_ends_with($snake, 's')) {
            return $snake;
        }

        if (str_ends_with($snake, 'y') && !preg_match('/[aeiou]y$/i', $snake)) {
            return substr($snake, 0, -1) . 'ies';
        }

        return $snake . 's';
    }

    /**
     * Valida identificador snake_case (só a-z, 0-9, _).
     */
    public static function assert_identifier(string $name, string $label = 'nome'): void
    {
        if ($name === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException(
                "{$label} inválido: use letras minúsculas, números e underscore (ex.: user_data)."
            );
        }
    }

    /**
     * Normaliza path relativo (sem .. / absoluto).
     *
     * @return list<string>
     */
    public static function path_segments(string $path): array
    {
        $path = str_replace('\\', '/', trim($path));
        $path = trim($path, '/');

        if ($path === '') {
            return [];
        }

        $parts = [];

        foreach (explode('/', $path) as $part) {
            $part = trim($part);

            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..' || str_contains($part, ':')) {
                throw new \InvalidArgumentException('Caminho inválido.');
            }

            $parts[] = self::snake($part);
        }

        return $parts;
    }

    /**
     * Escreve arquivo se não existir. Cria diretórios.
     */
    public static function write_file(string $absolutePath, string $contents): void
    {
        $dir = dirname($absolutePath);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Não foi possível criar o diretório: {$dir}");
        }

        if (is_file($absolutePath)) {
            throw new \RuntimeException("Arquivo já existe: {$absolutePath}");
        }

        if (file_put_contents($absolutePath, $contents) === false) {
            throw new \RuntimeException("Falha ao escrever: {$absolutePath}");
        }
    }

    /**
     * Caminho relativo à raiz do projeto (para echo).
     */
    public static function relative(string $absolutePath): string
    {
        $base = str_replace('\\', '/', base_path());
        $path = str_replace('\\', '/', $absolutePath);

        if (str_starts_with($path, $base . '/')) {
            return substr($path, strlen($base) + 1);
        }

        return $path;
    }

    /**
     * Extrai flags e argumentos posicionais de argv (após o comando).
     *
     * @param list<string> $argv
     * @return array{0: list<string>, 1: array<string, string|bool>}
     */
    public static function parse_argv(array $argv): array
    {
        $positionals = [];
        $flags       = [];

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '-m' || $arg === '--migration') {
                $flags['migration'] = true;
                continue;
            }

            if ($arg === '--uuid') {
                $flags['uuid'] = true;
                continue;
            }

            if ($arg === '--no-uuid') {
                $flags['uuid'] = false;
                continue;
            }

            if (str_starts_with($arg, '--prefix=')) {
                $flags['prefix'] = substr($arg, 9);
                continue;
            }

            if (str_starts_with($arg, '--table=')) {
                $flags['table'] = substr($arg, 8);
                continue;
            }

            if (str_starts_with($arg, '--alias=')) {
                $flags['alias'] = substr($arg, 8);
                continue;
            }

            if (str_starts_with($arg, '--')) {
                throw new \InvalidArgumentException("Flag desconhecida: {$arg}");
            }

            $positionals[] = $arg;
        }

        return [$positionals, $flags];
    }
}
