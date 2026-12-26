<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * key:generate — writes app_key in config/system.php, or in .env when the config
 * reads the key from there ('app_key' => env('APP_KEY', '')).
 *
 *   php mucrm key:generate          writes a new key, if app_key is empty
 *   php mucrm key:generate --show   only prints a key, without writing
 *
 * An app_key that is already set is never replaced: it signs the queue jobs, and changing
 * it here would make the waiting ones be refused. To change the key safely, use php mucrm key:rotate.
 *
 * It does not start the framework, so it works before the database is configured.
 */
final class key_generate_command
{
    private const KEY = "/^([ \\t]*(['\"])app_key\\2[ \\t]*=>[ \\t]*)(['\"])(.*?)\\3/m";

    /** Finds 'app_key' => env('APP_KEY'...) in config/system.php. */
    private const FROM_ENV = "/(['\"])app_key\\1\\s*=>\\s*env\\(\\s*(['\"])APP_KEY\\2/";

    /** Finds the APP_KEY=... line in .env. */
    private const ENV_LINE = '/^([ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=)(.*)$/m';

    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        $args = array_slice($argv, 2);
        $key  = bin2hex(random_bytes(32));

        if ($args === ['--show']) {
            $out->line($key);

            return 0;
        }

        if ($args !== []) {
            $out->error('ERROR: unknown option: ' . implode(' ', $args));
            $out->error('Usage: php mucrm key:generate [--show]');

            return 1;
        }

        $path   = kernel::base_path('config/system.php');
        $source = is_file($path) ? (string) file_get_contents($path) : '';

        if (preg_match(self::FROM_ENV, $source)) {
            return $this->write_to_env($key, $out);
        }

        if (!preg_match(self::KEY, $source, $match)) {
            $out->error("ERROR: could not find 'app_key' in config/system.php. Add:");
            $out->error("  'app_key' => '{$key}',");

            return 1;
        }

        if ($match[4] !== '') {
            $out->error('app_key is already set in config/system.php. Nothing was changed.');
            $out->error('It signs queue jobs: changing the key invalidates the ones waiting.');
            $out->error('To generate another, clear the current value and run it again.');

            return 1;
        }

        $updated = preg_replace_callback(
            self::KEY,
            static fn (array $m): string => $m[1] . $m[3] . $key . $m[3],
            $source,
            1
        );

        if (!is_string($updated) || file_put_contents($path, $updated) === false) {
            $out->error('ERROR: could not write config/system.php.');

            return 1;
        }

        $out->line('app_key written to config/system.php.');
        key_rotate_command::clear_compiled_config($out);

        return 0;
    }

    /**
     * Writes APP_KEY in .env: fills the empty line or appends one at the end. A key
     * that is already filled stays as it is, same as in config/system.php.
     */
    private function write_to_env(string $key, output $out): int
    {
        $path = kernel::base_path('.env');

        if (!is_file($path)) {
            $out->error('ERROR: config/system.php reads app_key from .env, but .env does not exist.');
            $out->error(is_file(kernel::base_path('.env.example'))
                ? 'Create it from the example: cp .env.example .env'
                : 'Create .env at the project root.');

            return 1;
        }

        $source = (string) file_get_contents($path);

        if (preg_match(self::ENV_LINE, $source, $match)) {
            $current = trim($match[2], " \t\r\"'");

            if ($current !== '') {
                $out->error('APP_KEY is already set in .env. Nothing was changed.');
                $out->error('It signs queue jobs: changing the key invalidates the ones waiting.');
                $out->error('To generate another, clear the current value and run it again.');

                return 1;
            }

            // Keep the \r when the .env has Windows line breaks (\r\n): the pattern takes it with the value.
            $eol     = str_ends_with($match[2], "\r") ? "\r" : '';
            $updated = preg_replace_callback(self::ENV_LINE, static fn (array $m): string => $m[1] . $key . $eol, $source, 1);
        } else {
            $newline = str_contains($source, "\r\n") ? "\r\n" : "\n";
            $updated = ($source === '' || str_ends_with($source, "\n") ? $source : $source . $newline) . 'APP_KEY=' . $key . $newline;
        }

        if (!is_string($updated) || file_put_contents($path, $updated) === false) {
            $out->error('ERROR: could not write .env.');

            return 1;
        }

        \MUCRM\engine\support\env::reset();

        $out->line('APP_KEY written to .env.');
        key_rotate_command::clear_compiled_config($out);

        return 0;
    }
}
