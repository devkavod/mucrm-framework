<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\queue\worker;
use MUCRM\engine\support\app_key;

/**
 * key:rotate — troca a app_key sem perder o que já foi cifrado ou assinado.
 *
 *   php mucrm key:rotate             chave nova; a atual vai para as anteriores
 *   php mucrm key:rotate --keep=3    e guarda só as 3 anteriores mais recentes
 *
 * Grava onde a chave já está: no .env (APP_KEY e APP_PREVIOUS_KEYS) quando o
 * config/system.php lê de lá, ou direto no config/system.php ('app_key' e
 * 'previous_keys', texto separado por vírgula). Depois pede o reinício dos workers da
 * fila (jobs:restart), para eles lerem a chave nova.
 *
 * Use em vazamento, saída de alguém com acesso ao servidor ou na troca anual. Quando
 * tudo tiver sido regravado com a chave nova (crypt::reencrypt), tire as antigas.
 *
 * Não inicializa o engine.
 */
final class key_rotate_command
{
    private const KEY = "/^([ \\t]*(['\"])app_key\\2[ \\t]*=>[ \\t]*)(['\"])(.*?)\\3/m";

    private const PREVIOUS = "/^([ \\t]*(['\"])previous_keys\\2[ \\t]*=>[ \\t]*)(['\"])(.*?)\\3/m";

    /** 'previous_keys' => [ ... ] (lista no PHP: o comando não reescreve). */
    private const PREVIOUS_ARRAY = "/(['\"])previous_keys\\1\\s*=>\\s*(\\[|array\\s*\\()/";

    private const KEY_FROM_ENV = "/(['\"])app_key\\1\\s*=>\\s*env\\(\\s*(['\"])APP_KEY\\2/";

    private const PREVIOUS_FROM_ENV = "/(['\"])previous_keys\\1\\s*=>\\s*env\\(\\s*(['\"])APP_PREVIOUS_KEYS\\2/";

    private const ENV_KEY = '/^([ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=)(.*)$/m';

    private const ENV_PREVIOUS = '/^([ \t]*(?:export[ \t]+)?APP_PREVIOUS_KEYS[ \t]*=)(.*)$/m';

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $keep = null;

        foreach (array_slice($argv, 2) as $arg) {
            if (preg_match('/^--keep=(\d+)$/', $arg, $match) && (int) $match[1] >= 1) {
                $keep = (int) $match[1];

                continue;
            }

            $out->error('ERRO: opção desconhecida: ' . $arg);
            $out->error('Uso: php mucrm key:rotate [--keep=N]   (N: quantas chaves anteriores guardar, a partir de 1)');

            return 1;
        }

        $config = kernel::base_path('config/system.php');
        $source = is_file($config) ? (string) file_get_contents($config) : '';
        $new    = app_key::generate();

        $result = preg_match(self::KEY_FROM_ENV, $source)
            ? $this->rotate_in_env($source, $new, $keep, $out)
            : $this->rotate_in_config($config, $source, $new, $keep, $out);

        if ($result !== 0) {
            return $result;
        }

        try {
            worker::request_restart();
            $out->line('Workers da fila: pedido de reinício enviado (jobs:restart). Em outros servidores,');
            $out->line('copie a chave nova e rode php mucrm jobs:restart em cada um.');
        } catch (\Throwable $e) {
            $out->error('Aviso: não consegui pedir o reinício dos workers (' . $e->getMessage() . '). Reinicie o jobs:work.');
        }

        return 0;
    }

    /**
     * Lista nova de anteriores: a atual na frente, sem repetidas, cortada em $keep.
     *
     * @param list<string> $previous
     * @return list<string>
     */
    public static function next_previous(string $current, array $previous, ?int $keep): array
    {
        $list = [];

        foreach (array_merge([$current], $previous) as $key) {
            $key = trim($key);

            if ($key !== '' && !in_array($key, $list, true)) {
                $list[] = $key;
            }
        }

        return $keep === null ? $list : array_slice($list, 0, $keep);
    }

    private function rotate_in_env(string $config, string $new, ?int $keep, output $out): int
    {
        if (!preg_match(self::PREVIOUS_FROM_ENV, $config)) {
            $out->error('ERRO: o config/system.php não lê as chaves anteriores. Sem isso a chave atual');
            $out->error('se perderia na troca. Acrescente, abaixo da app_key:');
            $out->error("  'previous_keys' => env('APP_PREVIOUS_KEYS', ''),");

            return 1;
        }

        $path = kernel::base_path('.env');

        if (!is_file($path)) {
            $out->error('ERRO: o config/system.php lê a app_key do .env, mas o .env não existe.');

            return 1;
        }

        $source  = (string) file_get_contents($path);
        $current = preg_match(self::ENV_KEY, $source, $match) ? self::unquote($match[2]) : '';

        if ($current === '') {
            $out->error('ERRO: a APP_KEY está vazia; não há o que trocar. Use php mucrm key:generate.');

            return 1;
        }

        $previous = preg_match(self::ENV_PREVIOUS, $source, $prevMatch) ? explode(',', self::unquote($prevMatch[2])) : [];
        $list     = implode(',', self::next_previous($current, $previous, $keep));
        $newline  = str_contains($source, "\r\n") ? "\r\n" : "\n";

        // Mantém o \r de um .env com CRLF: o (.*) do padrão para antes do \n.
        $updated = preg_replace_callback(self::ENV_KEY, static fn (array $m): string => $m[1] . $new . (str_ends_with($m[2], "\r") ? "\r" : ''), $source, 1);

        if (preg_match(self::ENV_PREVIOUS, (string) $updated)) {
            $updated = preg_replace_callback(self::ENV_PREVIOUS, static fn (array $m): string => $m[1] . $list . (str_ends_with($m[2], "\r") ? "\r" : ''), (string) $updated, 1);
        } else {
            // Logo abaixo da APP_KEY.
            $updated = preg_replace_callback(self::ENV_KEY, static function (array $m) use ($list, $newline): string {
                $cr = str_ends_with($m[2], "\r") ? "\r" : '';

                return $m[0] . ($cr === '' ? $newline : "\n") . 'APP_PREVIOUS_KEYS=' . $list . $cr;
            }, (string) $updated, 1);
        }

        if (!is_string($updated) || file_put_contents($path, $updated) === false) {
            $out->error('ERRO: não foi possível gravar o .env.');

            return 1;
        }

        \MUCRM\engine\support\env::reset();

        $out->line('APP_KEY nova gravada no .env. A anterior foi para APP_PREVIOUS_KEYS: o que foi');
        $out->line('cifrado ou assinado com ela (dados, jobs na fila, links) continua valendo.');

        return 0;
    }

    private function rotate_in_config(string $path, string $source, string $new, ?int $keep, output $out): int
    {
        if (!preg_match(self::KEY, $source, $match)) {
            $out->error("ERRO: não encontrei 'app_key' em config/system.php.");

            return 1;
        }

        if ($match[4] === '') {
            $out->error('ERRO: a app_key está vazia; não há o que trocar. Use php mucrm key:generate.');

            return 1;
        }

        if (preg_match(self::PREVIOUS_ARRAY, $source)) {
            $out->error("ERRO: 'previous_keys' está como lista no config/system.php e o comando não");
            $out->error("reescreve listas. Use texto separado por vírgula: 'previous_keys' => 'chave1,chave2',");

            return 1;
        }

        $current = $match[4];

        if (!preg_match(self::PREVIOUS, $source, $prevMatch)) {
            $out->error("ERRO: falta 'previous_keys' no config/system.php. Sem isso a chave atual se");
            $out->error('perderia na troca. Acrescente, abaixo da app_key:');
            $out->error("  'previous_keys' => '',");

            return 1;
        }

        $list = implode(',', self::next_previous($current, explode(',', $prevMatch[4]), $keep));

        $updated = preg_replace_callback(self::KEY, static fn (array $m): string => $m[1] . $m[3] . $new . $m[3], $source, 1);
        $updated = preg_replace_callback(self::PREVIOUS, static fn (array $m): string => $m[1] . $m[3] . $list . $m[3], (string) $updated, 1);

        if (!is_string($updated) || file_put_contents($path, $updated) === false) {
            $out->error('ERRO: não foi possível gravar config/system.php.');

            return 1;
        }

        $out->line("app_key nova gravada em config/system.php. A anterior foi para 'previous_keys': o que");
        $out->line('foi cifrado ou assinado com ela (dados, jobs na fila, links) continua valendo.');

        return 0;
    }

    /** Valor do .env sem espaços nem aspas. */
    private static function unquote(string $value): string
    {
        return trim($value, " \t\r\"'");
    }
}
