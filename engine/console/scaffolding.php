<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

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
     * UserProfile / user_profile / user-profile / userProfile → UserProfile
     * (nome de componente Vue/React).
     */
    public static function pascal(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', self::snake($name))));
    }

    /**
     * Separa um nome com caminho: Admin/UserProfile → [['admin'], 'UserProfile'].
     * As pastas saem em snake_case; o nome final volta como foi digitado, para o
     * chamador converter (snake_case no PHP, PascalCase no Vue/React).
     *
     * @return array{0: list<string>, 1: string}
     */
    public static function split_name(string $name, string $label = 'Nome'): array
    {
        $name = trim(str_replace('\\', '/', $name), '/');

        if ($name === '' || !preg_match('#^[A-Za-z][A-Za-z0-9_\-]*(/[A-Za-z][A-Za-z0-9_\-]*)*$#', $name)) {
            throw new \InvalidArgumentException(
                "{$label} inválido: use letras, números, _ e / para pastas (ex.: Admin/Dashboard)."
            );
        }

        $parts = explode('/', $name);
        $base  = (string) array_pop($parts);

        return [array_map(self::snake(...), $parts), $base];
    }

    /**
     * Escreve um arquivo novo. Cria diretórios. Nunca sobrescreve.
     *
     * @throws files_exist_exception Se o arquivo já existir.
     */
    public static function write_file(string $absolutePath, string $contents): void
    {
        self::write_files([$absolutePath => $contents]);
    }

    /**
     * Escreve um conjunto de arquivos novos: tudo ou nada.
     *
     * Confere todos os destinos antes de gravar o primeiro. Se algum já existir, nenhum
     * arquivo é criado nem alterado e a exceção lista os que existem. Não há --force:
     * um arquivo existente pode ter sido personalizado e nunca é sobrescrito.
     *
     * @param array<string, string> $files caminho absoluto => conteúdo
     * @param list<string>          $also  Outros caminhos que, se existirem, também impedem a geração.
     * @param bool                  $lf    Grava as quebras de linha em LF (moldes gerados); false copia como veio.
     * @throws files_exist_exception
     */
    public static function write_files(array $files, array $also = [], bool $lf = true): void
    {
        $existing = [];

        foreach (array_merge(array_keys($files), $also) as $path) {
            if (file_exists($path)) {
                $existing[] = self::relative($path);
            }
        }

        if ($existing !== []) {
            throw new files_exist_exception(array_values(array_unique($existing)));
        }

        foreach ($files as $path => $contents) {
            $dir = dirname($path);

            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Não foi possível criar o diretório: {$dir}");
            }

            // Sempre LF: os moldes vivem no código do framework e, num checkout com
            // core.autocrlf, chegariam em CRLF (ou misturados com os \n dos geradores).
            if ($lf) {
                $contents = str_replace("\r\n", "\n", $contents);
            }

            // x: falha se o arquivo surgir entre a conferência e a gravação.
            $handle = @fopen($path, 'x');

            if ($handle === false || fwrite($handle, $contents) === false) {
                throw new \RuntimeException('Falha ao escrever: ' . self::relative($path));
            }

            fclose($handle);
        }
    }

    /**
     * Mostra o erro de um comando make:*. Arquivos existentes não são erro de uso:
     * a mensagem sai sozinha, sem o "Uso:".
     */
    public static function fail(output $out, \Throwable $e, callable $usage): int
    {
        if ($e instanceof files_exist_exception) {
            foreach (explode("\n", $e->getMessage()) as $line) {
                $out->error($line);
            }

            return 1;
        }

        $out->error('ERRO: ' . $e->getMessage());
        $usage($out);

        return 1;
    }

    /**
     * Caminho relativo à raiz do projeto (para echo).
     */
    public static function relative(string $absolutePath): string
    {
        $base = str_replace('\\', '/', kernel::base_path());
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

            if ($arg === '--resource') {
                $flags['resource'] = true;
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

            if (str_starts_with($arg, '--module=')) {
                $flags['module'] = substr($arg, 9);
                continue;
            }

            if (str_starts_with($arg, '--command=')) {
                $flags['command'] = substr($arg, 10);
                continue;
            }

            if ($arg === '--unit') {
                $flags['unit'] = true;
                continue;
            }

            if (str_starts_with($arg, '--model=')) {
                $flags['model'] = substr($arg, 8);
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
