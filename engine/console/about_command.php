<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\foundation\{health, maintenance};
use MUCRM\engine\support\{env, stack, storage, url_manager};

/**
 * about — shows how the project is on this machine, to find a server problem quickly.
 *
 *   php mucrm about
 *
 * Shows version, environment, debug, theme, stack, database (and whether it connects), cache,
 * maintenance mode, the upload disk, writable folders and .env (APP_KEY and the keys from
 * .env.example that are missing). At the end, it lists what needs attention.
 *
 * Read only: it does not change anything in the project.
 */
final class about_command
{
    private const LABEL_WIDTH = 26;

    /** @var list<string> What needs attention (shown at the end). */
    private array $problems = [];

    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        if (count($argv) > 2) {
            $out->error('Usage: php mucrm about');

            return 1;
        }

        $this->problems = [];

        $this->application($out);
        $this->database($out);
        $this->cache($out);
        $this->files($out);
        $this->env_file($out);

        $out->line();

        if ($this->problems === []) {
            $out->line('All good.');

            return 0;
        }

        $out->line('Attention:');

        foreach ($this->problems as $problem) {
            $out->line("  - {$problem}");
        }

        return 0;
    }

    /** Warning shown by the commands of a deploy (migrate and cache:compile) when APP_URL is missing. */
    public static function warn_missing_address(output $out): void
    {
        if (url_manager::address_is_missing()) {
            $out->line();
            $out->line('WARNING: APP_URL is empty in .env. Fill in the address of the site, such as https://www.example.com.');
            $out->line('Without it, the "forgot password" and email confirmation messages are not sent.');
        }
    }

    private function application(output $out): void
    {
        $environment = (string) (config('system.environment') ?: 'production');
        $debug       = (bool) config('system.debug');

        $this->section($out, 'Application');
        $this->row($out, 'Name', (string) (config('app.server.name') ?: 'MUCRM'));
        $this->row($out, 'MUCRM', $this->version());
        $this->row($out, 'PHP', PHP_VERSION);
        $this->row($out, 'Environment', $environment);
        $this->row($out, 'Debug', $debug ? 'on' : 'off');
        $this->row($out, 'URL', (string) (config('system.url') ?: '(automatic)'));
        $this->row($out, 'Timezone', (string) (config('system.timezone') ?: date_default_timezone_get()));
        $this->row($out, 'Theme', (string) (config('system.theme') ?: 'default'));
        $this->row($out, 'Stack', stack::current());

        if ($debug && $environment === 'production') {
            $this->problems[] = 'debug is on in production: APP_DEBUG=false in .env';
        }

        // Without the site address, emails with links are refused (url_manager::require_fixed_url).
        if (url_manager::address_is_missing()) {
            $this->problems[] = 'the site address is empty: APP_URL in .env (without it the password reset and email confirmation links are refused)';
        }
    }

    private function database(output $out): void
    {
        $driver = (string) config('system.database.default');

        $this->section($out, 'Database');

        if ($driver === '') {
            $this->row($out, 'Driver', '(none)');

            return;
        }

        $connection = (array) config("system.database.{$driver}.connection", []);
        $host       = (string) ($connection['host'] ?? '');
        $port       = (string) ($connection['port'] ?? '');

        $this->row($out, 'Driver', $driver);
        $this->row($out, 'Database', ($connection['database'] ?? '') . ' at ' . $host . ($port !== '' ? ":{$port}" : ''));

        $result = health::database();

        if ($result === true) {
            $this->row($out, 'Connection', 'ok');

            return;
        }

        $this->row($out, 'Connection', 'FAILED');
        $this->problems[] = "the database does not connect: {$result}";
    }

    private function cache(output $out): void
    {
        $compiled = is_file(kernel::base_path('storage/framework/cache/config.php'));
        $down     = maintenance::active();

        $this->section($out, 'Cache and maintenance');
        $this->row($out, 'Compiled cache', $compiled ? 'yes (after changing config or .env: cache:clear)' : 'no');
        $this->row($out, 'Maintenance', $down ? 'ON (php mucrm up)' : 'off');

        if ($down) {
            $this->problems[] = 'the site is in maintenance: php mucrm up';
        }
    }

    private function files(output $out): void
    {
        $this->section($out, 'Files');

        try {
            $disk   = storage::default_disk();
            $config = storage::disk($disk);
        } catch (\Throwable $e) {
            $this->row($out, 'Upload disk', 'ERROR');
            $this->problems[] = $e->getMessage();

            return;
        }

        $this->row($out, 'Upload disk', $disk . ($config['driver'] === 's3' ? ' (S3, bucket ' . ($config['bucket'] ?? '') . ')' : ''));
        $this->row($out, 'Upload URL', storage::base_url($disk) ?: '(not public)');

        // R2 only shows the files on a public domain, not at the API address.
        if ($config['driver'] === 's3' && (string) ($config['url'] ?? '') === ''
            && str_contains((string) ($config['endpoint'] ?? ''), 'r2.cloudflarestorage.com')) {
            $this->problems[] = 'R2 without AWS_URL: set the bucket public domain (your own domain or r2.dev), or images will not open';
        }

        $this->writable($out, 'storage');

        if ($config['driver'] === 'local') {
            $this->uploads_folder($out, trim((string) ($config['root'] ?? 'public/uploads'), '/'));
        }
    }

    /**
     * Checks the folder of the uploaded files. It is created on the first upload, so it may not
     * exist yet, as long as the folder above it is writable.
     */
    private function uploads_folder(output $out, string $folder): void
    {
        if (is_dir(kernel::base_path($folder))) {
            $this->writable($out, $folder);

            return;
        }

        $parent = dirname($folder);

        while ($parent !== '.' && $parent !== '' && !is_dir(kernel::base_path($parent))) {
            $parent = dirname($parent);
        }

        if (is_writable(kernel::base_path($parent === '.' ? '' : $parent))) {
            $this->row($out, "{$folder}/", 'created on the first upload');

            return;
        }

        $this->row($out, "{$folder}/", 'NO PERMISSION TO CREATE');
        $this->problems[] = "PHP cannot create {$folder}/: grant write permission on " . ($parent === '.' ? 'the project root' : "{$parent}/");
    }

    /** Prints "folder/ ... writable". A missing folder, or one that cannot be written, becomes a problem. */
    private function writable(output $out, string $folder): void
    {
        $path = kernel::base_path($folder);

        if (!is_dir($path)) {
            $this->row($out, "{$folder}/", 'DOES NOT EXIST');
            $this->problems[] = "the folder {$folder}/ does not exist: php mucrm storage:prepare";

            return;
        }

        if (!is_writable($path)) {
            $this->row($out, "{$folder}/", 'NO WRITE PERMISSION');
            $this->problems[] = "{$folder}/ has no write permission for the PHP user: php mucrm storage:prepare";

            return;
        }

        $this->row($out, "{$folder}/", 'writable');
    }

    private function env_file(output $out): void
    {
        $envPath     = kernel::base_path('.env');
        $examplePath = kernel::base_path('.env.example');
        $hasEnv      = is_file($envPath);

        $this->section($out, '.env');

        if (!$hasEnv && !is_file($examplePath)) {
            $this->row($out, 'File', '(the project does not use .env)');

            return;
        }

        $this->row($out, 'File', $hasEnv ? 'found' : 'NOT FOUND');

        if (!$hasEnv) {
            $this->problems[] = 'no .env: cp .env.example .env and adjust the values';
        }

        $hasKey = (string) config('system.app_key') !== '';
        $this->row($out, 'APP_KEY', $hasKey ? 'set' : 'EMPTY');

        if (!$hasKey) {
            $this->problems[] = 'APP_KEY is empty: php mucrm key:generate';
        }

        // The previous keys only read old data. After everything is encrypted with the new key, they can be removed.
        $previous = \MUCRM\engine\support\app_key::previous();

        if ($previous !== []) {
            $this->row($out, 'Previous keys', (string) count($previous) . (in_array(\MUCRM\engine\support\app_key::legacy(), $previous, true) ? ' (includes legacy)' : ''));
        }

        if (!$hasEnv || !is_file($examplePath)) {
            return;
        }

        $missing = array_keys(array_diff_key(
            env::parse((string) file_get_contents($examplePath)),
            env::parse((string) file_get_contents($envPath))
        ));

        $this->row($out, 'Missing from .env.example', $missing === [] ? 'none' : implode(', ', $missing));

        if ($missing !== []) {
            $this->problems[] = 'missing from .env: ' . implode(', ', $missing) . ' (see .env.example)';
        }
    }

    /** Returns the framework version installed by Composer. */
    private function version(): string
    {
        try {
            return (string) \Composer\InstalledVersions::getPrettyVersion('devkavod/mucrm-framework');
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    private function section(output $out, string $title): void
    {
        $out->line();
        $out->line($title);
    }

    /** Prints "  Name ............ value". */
    private function row(output $out, string $label, string $value): void
    {
        $dots = max(2, self::LABEL_WIDTH - mb_strlen($label));

        $out->line('  ' . $label . ' ' . str_repeat('.', $dots) . ' ' . $value);
    }
}
