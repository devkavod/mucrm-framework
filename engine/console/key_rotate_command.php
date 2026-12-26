<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\foundation\autoload_runtime;
use MUCRM\engine\queue\worker;
use MUCRM\engine\support\app_key;

/**
 * key:rotate — changes app_key without losing what was already encrypted or signed.
 *
 *   php mucrm key:rotate             a new key; the current one moves to the previous keys
 *   php mucrm key:rotate --keep=3    and keeps only the 3 most recent previous keys
 *
 * Writes where the key already is: in .env (APP_KEY and APP_PREVIOUS_KEYS) when
 * config/system.php reads from there, or straight in config/system.php ('app_key' and
 * 'previous_keys', comma-separated text). Then it asks the queue workers to restart
 * (jobs:restart), so they pick up the new key.
 *
 * Use it after a leak, when someone with server access leaves, or on the yearly rotation. Once
 * everything has been rewritten with the new key (crypt::reencrypt), drop the old ones.
 *
 * It does not start the framework.
 */
final class key_rotate_command
{
    private const KEY = "/^([ \\t]*(['\"])app_key\\2[ \\t]*=>[ \\t]*)(['\"])(.*?)\\3/m";

    private const PREVIOUS = "/^([ \\t]*(['\"])previous_keys\\2[ \\t]*=>[ \\t]*)(['\"])(.*?)\\3/m";

    /** Finds 'previous_keys' => [ ... ] (a PHP list, which the command does not change). */
    private const PREVIOUS_ARRAY = "/(['\"])previous_keys\\1\\s*=>\\s*(\\[|array\\s*\\()/";

    private const KEY_FROM_ENV = "/(['\"])app_key\\1\\s*=>\\s*env\\(\\s*(['\"])APP_KEY\\2/";

    private const PREVIOUS_FROM_ENV = "/(['\"])previous_keys\\1\\s*=>\\s*env\\(\\s*(['\"])APP_PREVIOUS_KEYS\\2/";

    private const ENV_KEY = '/^([ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=)(.*)$/m';

    private const ENV_PREVIOUS = '/^([ \t]*(?:export[ \t]+)?APP_PREVIOUS_KEYS[ \t]*=)(.*)$/m';

    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        $keep = null;

        foreach (array_slice($argv, 2) as $arg) {
            if (preg_match('/^--keep=(\d+)$/', $arg, $match) && (int) $match[1] >= 1) {
                $keep = (int) $match[1];

                continue;
            }

            $out->error('ERROR: unknown option: ' . $arg);
            $out->error('Usage: php mucrm key:rotate [--keep=N]   (N: how many previous keys to keep, from 1)');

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

        self::clear_compiled_config($out);

        try {
            worker::request_restart();
            $out->line('Queue workers: restart requested (jobs:restart). On other servers,');
            $out->line('copy the new key and run php mucrm jobs:restart on each one.');
        } catch (\Throwable $e) {
            $out->error('Warning: could not request a worker restart (' . $e->getMessage() . '). Restart jobs:work.');
        }

        return 0;
    }

    /**
     * Deletes the config file made by cache:compile. The site reads the key from it: without
     * deleting it, the new key would have no effect. Also used by key:generate.
     */
    public static function clear_compiled_config(output $out): void
    {
        if (!is_file(kernel::base_path('storage/framework/cache/config.php'))) {
            return;
        }

        autoload_runtime::clear_production_cache(kernel::base_path());

        $out->line('The compiled cache still had the old key and was deleted: run php mucrm cache:compile.');
    }

    /**
     * Builds the new list of previous keys: the current one first, none repeated, at most $keep.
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
            $out->error('ERROR: config/system.php does not read the previous keys. Without that the current key');
            $out->error('would be lost on rotation. Add this, below app_key:');
            $out->error("  'previous_keys' => env('APP_PREVIOUS_KEYS', ''),");

            return 1;
        }

        $path = kernel::base_path('.env');

        if (!is_file($path)) {
            $out->error('ERROR: config/system.php reads app_key from .env, but .env does not exist.');

            return 1;
        }

        $source  = (string) file_get_contents($path);
        $current = preg_match(self::ENV_KEY, $source, $match) ? self::unquote($match[2]) : '';

        if ($current === '') {
            $out->error('ERROR: APP_KEY is empty; there is nothing to rotate. Use php mucrm key:generate.');

            return 1;
        }

        $previous = preg_match(self::ENV_PREVIOUS, $source, $prevMatch) ? explode(',', self::unquote($prevMatch[2])) : [];
        $list     = implode(',', self::next_previous($current, $previous, $keep));
        $newline  = str_contains($source, "\r\n") ? "\r\n" : "\n";

        // Keep the \r when the .env has Windows line breaks (\r\n): the pattern takes it with the value.
        $updated = preg_replace_callback(self::ENV_KEY, static fn (array $m): string => $m[1] . $new . (str_ends_with($m[2], "\r") ? "\r" : ''), $source, 1);

        if (preg_match(self::ENV_PREVIOUS, (string) $updated)) {
            $updated = preg_replace_callback(self::ENV_PREVIOUS, static fn (array $m): string => $m[1] . $list . (str_ends_with($m[2], "\r") ? "\r" : ''), (string) $updated, 1);
        } else {
            // Write the line right below APP_KEY.
            $updated = preg_replace_callback(self::ENV_KEY, static function (array $m) use ($list, $newline): string {
                $cr = str_ends_with($m[2], "\r") ? "\r" : '';

                return $m[0] . ($cr === '' ? $newline : "\n") . 'APP_PREVIOUS_KEYS=' . $list . $cr;
            }, (string) $updated, 1);
        }

        if (!is_string($updated) || file_put_contents($path, $updated) === false) {
            $out->error('ERROR: could not write .env.');

            return 1;
        }

        \MUCRM\engine\support\env::reset();

        $out->line('New APP_KEY written to .env. The previous one went to APP_PREVIOUS_KEYS: what was');
        $out->line('encrypted or signed with it (data, queued jobs, links) still works.');

        return 0;
    }

    private function rotate_in_config(string $path, string $source, string $new, ?int $keep, output $out): int
    {
        if (!preg_match(self::KEY, $source, $match)) {
            $out->error("ERROR: could not find 'app_key' in config/system.php.");

            return 1;
        }

        if ($match[4] === '') {
            $out->error('ERROR: app_key is empty; there is nothing to rotate. Use php mucrm key:generate.');

            return 1;
        }

        if (preg_match(self::PREVIOUS_ARRAY, $source)) {
            $out->error("ERROR: 'previous_keys' is a list in config/system.php and the command does not");
            $out->error("rewrite lists. Use comma-separated text: 'previous_keys' => 'key1,key2',");

            return 1;
        }

        $current = $match[4];

        if (!preg_match(self::PREVIOUS, $source, $prevMatch)) {
            $out->error("ERROR: 'previous_keys' is missing from config/system.php. Without it the current key");
            $out->error('would be lost on rotation. Add this, below app_key:');
            $out->error("  'previous_keys' => '',");

            return 1;
        }

        $list = implode(',', self::next_previous($current, explode(',', $prevMatch[4]), $keep));

        $updated = preg_replace_callback(self::KEY, static fn (array $m): string => $m[1] . $m[3] . $new . $m[3], $source, 1);
        $updated = preg_replace_callback(self::PREVIOUS, static fn (array $m): string => $m[1] . $m[3] . $list . $m[3], (string) $updated, 1);

        if (!is_string($updated) || file_put_contents($path, $updated) === false) {
            $out->error('ERROR: could not write config/system.php.');

            return 1;
        }

        $out->line("New app_key written to config/system.php. The previous one went to 'previous_keys': what");
        $out->line('was encrypted or signed with it (data, queued jobs, links) still works.');

        return 0;
    }

    /** Removes the spaces and quotes around a .env value. */
    private static function unquote(string $value): string
    {
        return trim($value, " \t\r\"'");
    }
}
