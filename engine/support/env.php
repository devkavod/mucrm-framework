<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;

/**
 * Variáveis do arquivo .env da raiz do projeto, lidas pelo helper env():
 *
 *   // config/system.php
 *   'host'     => env('DB_HOST', '127.0.0.1'),
 *   'password' => env('DB_PASSWORD', ''),
 *
 * O .env fica fora do Git: cada máquina tem o seu, com o que muda de um lugar para
 * outro (banco, senhas, debug). No deploy por releases ele é um arquivo compartilhado,
 * então um release novo já sobe com o banco configurado.
 *
 * Uma variável que já existe no ambiente do servidor (painel, Docker, export) vale
 * mais que a do .env.
 *
 * Formato, uma variável por linha:
 *
 *   # comentário
 *   DB_HOST=127.0.0.1
 *   DB_PASSWORD="senha com espaço e # no meio"
 *   APP_NAME='Minha Loja'
 *   export MAIL_PORT=587
 *
 * true, false, null e empty (com ou sem parênteses) viram true, false, null e ''.
 *
 * Nos testes (APP_ENV=testing no phpunit.xml), o .env.testing é lido por cima do .env:
 * basta ele ter o que muda, como o banco de teste (DB_DATABASE=loja_test).
 */
final class env
{
    /** @var array<string, string>|null Valores lidos do .env (null: ainda não leu). */
    private static ?array $values = null;

    /**
     * Valor da variável, ou $default quando ela não existe.
     *
     * O .env é lido na primeira chamada, da raiz do projeto.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::from_server($key);

        if ($value === null) {
            if (self::$values === null) {
                self::load(kernel::base_path());
            }

            $value = self::$values[$key] ?? null;
        }

        return $value === null ? $default : self::cast($value);
    }

    /**
     * Lê o .env da pasta informada (a raiz do projeto). Sem arquivo, nada é definido.
     */
    public static function load(string $basePath): void
    {
        self::$values = [];

        if ($basePath === '') {
            return;
        }

        foreach (self::files($basePath) as $file) {
            if (is_file($file)) {
                self::$values = array_merge(self::$values, self::parse((string) file_get_contents($file)));
            }
        }
    }

    /**
     * Arquivos lidos, na ordem: o .env e, nos testes, o .env.testing.
     *
     * @return list<string>
     */
    public static function files(string $basePath): array
    {
        $base  = rtrim(str_replace('\\', '/', $basePath), '/');
        $files = [$base . '/.env'];

        if (self::testing()) {
            $files[] = $base . '/.env.testing';
        }

        return $files;
    }

    /** APP_ENV=testing no ambiente do processo (o phpunit.xml define). */
    public static function testing(): bool
    {
        return self::from_server('APP_ENV') === 'testing';
    }

    /** Esquece o que foi lido: a próxima chamada de env() lê o .env de novo. */
    public static function reset(): void
    {
        self::$values = null;
    }

    /**
     * Transforma o conteúdo de um .env em [nome => valor]. Linhas que não seguem o
     * formato NOME=valor são ignoradas.
     *
     * @return array<string, string>
     */
    public static function parse(string $content): array
    {
        $values = [];

        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }

            $equals = strpos($line, '=');

            if ($equals === false) {
                continue;
            }

            $name = trim(substr($line, 0, $equals));

            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $name)) {
                continue;
            }

            $values[$name] = self::value(trim(substr($line, $equals + 1)));
        }

        return $values;
    }

    /**
     * Valor depois do "=":
     *   "entre aspas duplas"  aceita \n, \t, \" e \\
     *   'entre aspas simples' fica exatamente como está
     *   sem aspas             termina no " #" de um comentário no fim da linha
     */
    private static function value(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $quote = $raw[0];

        if ($quote === "'") {
            $end = strpos($raw, "'", 1);

            return $end === false ? substr($raw, 1) : substr($raw, 1, $end - 1);
        }

        if ($quote === '"') {
            // Até a próxima aspa que não tem uma barra antes.
            preg_match('/^"((?:[^"\\\\]|\\\\.)*)"?/s', $raw, $match);

            return strtr($match[1] ?? '', ['\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\"' => '"', '\\\\' => '\\']);
        }

        $comment = strpos($raw, ' #');

        return $comment === false ? $raw : rtrim(substr($raw, 0, $comment));
    }

    /** Variável do ambiente do servidor, se existir. */
    private static function from_server(string $key): ?string
    {
        $value = getenv($key);

        if (is_string($value)) {
            return $value;
        }

        return isset($_ENV[$key]) && is_string($_ENV[$key]) ? $_ENV[$key] : null;
    }

    /** true, false, null e empty escritos no .env viram os valores do PHP. */
    private static function cast(string $value): mixed
    {
        return match (strtolower($value)) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'null', '(null)'   => null,
            'empty', '(empty)' => '',
            default            => $value,
        };
    }
}
