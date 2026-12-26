<?php

namespace MUCRM\engine\console;

/**
 * The list of php mucrm commands, and the code that runs them.
 *
 * Used by the terminal (the `mucrm` file) and by who runs commands from
 * a web page (MUCRM Studio). Each command is a class with:
 *
 *     public function handle(array $argv, output $out): int
 *
 * where $argv has the same format as on the terminal: [0 => 'mucrm', 1 => command, 2.. => arguments].
 *
 * App commands (app/console/commands and app/modules/{modulo}/commands, classes that
 * extend console\command) are included: see command_registry. A framework name
 * cannot be used by the app.
 *
 * This class does NOT start the framework: the terminal calls autoload_runtime::boot()
 * first (when requires_boot() says so), and on a web page it is already running.
 */
final class application
{
    /** @var array<string, class-string> Command name => class that runs it. */
    private const COMMANDS = [
        'about'            => about_command::class,
        'assets:publish'   => assets_publish_command::class,
        'assets:clear'     => assets_clear_command::class,
        'cache:compile'    => cache_compile_command::class,
        'cache:clear'      => cache_clear_command::class,
        'cache:prune'      => cache_prune_command::class,
        'cron:run'         => cron_run_command::class,
        'docker'           => docker_command::class,
        'publish:inertia'  => publish_inertia_command::class,
        'publish:stack'    => publish_inertia_command::class,
        'publish:view'     => publish_view_command::class,
        'publish:storage'     => publish_file_command::class,
        'publish:auth'        => publish_file_command::class,
        'publish:permissions' => publish_file_command::class,
        'publish:security'    => publish_file_command::class,
        'publish:cors'        => publish_file_command::class,
        'publish:rate-limits' => publish_file_command::class,
        'publish:audits'      => publish_file_command::class,
        'publish:roles'       => publish_file_command::class,
        'publish:remember'    => publish_file_command::class,
        'route:list'       => route_list_command::class,
        'permission:list'  => permission_list_command::class,
        'serve'            => serve_command::class,
        // Other names for the same commands, used by old projects and installers.
        'inertia:install'  => publish_inertia_command::class,
        'inertia:publish'  => publish_inertia_command::class,
        'jobs:run'         => jobs_run_command::class,
        'jobs:work'        => jobs_work_command::class,
        'jobs:failed'      => jobs_failed_command::class,
        'jobs:retry'       => jobs_failed_command::class,
        'jobs:forget'      => jobs_failed_command::class,
        'jobs:flush'       => jobs_failed_command::class,
        'jobs:restart'     => jobs_restart_command::class,
        'websocket:serve'  => websocket_serve_command::class,
        'key:generate'     => key_generate_command::class,
        'key:rotate'       => key_rotate_command::class,
        'lang:list'        => lang_list_command::class,
        'lang:build'       => lang_build_command::class,
        'lang:clear'       => lang_clear_command::class,
        'lang:publish'     => lang_publish_command::class,
        'storage:prepare'  => storage_prepare_command::class,
        'down'             => maintenance_command::class,
        'up'               => maintenance_command::class,
        'make:migration'   => make_migration_command::class,
        'make:model'       => make_model_command::class,
        'make:handler'     => make_handler_command::class,
        'make:middleware'  => make_middleware_command::class,
        'make:job'         => make_job_command::class,
        'make:event'       => make_event_command::class,
        'make:listener'    => make_listener_command::class,
        'make:data'        => make_data_command::class,
        'make:page'        => make_page_command::class,
        'make:module'      => make_module_command::class,
        'make:seeder'      => make_seeder_command::class,
        'make:auth'        => make_auth_command::class,
        'make:command'     => make_command_command::class,
        'make:mail'        => make_mail_command::class,
        'make:notification' => make_notification_command::class,
        'make:test'        => make_test_command::class,
        'make:factory'     => make_factory_command::class,
        'db:seed'          => db_seed_command::class,
        'migrate'          => migrate_command::class,
        'migrate:rollback' => migrate_command::class,
        'migrate:reset'    => migrate_command::class,
        'migrate:refresh'  => migrate_command::class,
        'migrate:fresh'    => migrate_command::class,
        'migrate:status'   => migrate_command::class,
        'model:prune'       => model_prune_command::class,
        'privacy:export'    => privacy_command::class,
        'privacy:anonymize' => privacy_command::class,
    ];

    /**
     * Framework commands that may run on a schedule (see run_command_job).
     */
    private const SCHEDULABLE = ['model:prune'];

    /**
     * Commands that run without starting the framework:
     *
     * - cache:clear has to work even with an error in config/;
     * - publish:*, make:page, make:module, make:auth, key:generate and key:rotate only write files,
     *   even before the database exists;
     * - jobs:restart only writes storage/framework/queue-restart;
     * - down and up only write or delete storage/framework/down;
     * - storage:prepare only changes storage/;
     * - assets:* only copy or delete files;
     * - serve only starts the web server that comes with PHP.
     */
    private const WITHOUT_BOOT = [
        'cache:clear', 'cache:prune', 'key:generate', 'key:rotate', 'jobs:restart', 'storage:prepare', 'assets:publish', 'assets:clear', 'serve', 'down', 'up', 'publish:inertia', 'publish:stack', 'publish:view', 'inertia:install', 'inertia:publish',
        'publish:storage', 'publish:auth', 'publish:permissions', 'publish:security', 'publish:cors', 'publish:rate-limits', 'publish:audits', 'publish:roles', 'publish:remember',
        'make:page', 'make:module', 'make:auth', 'make:command', 'make:mail', 'make:notification', 'make:event', 'make:listener', 'make:test', 'make:factory',
    ];

    /** Returns the command name from the arguments (default: help). */
    public static function command_name(array $argv): string
    {
        return (string) ($argv[1] ?? 'help');
    }

    /** Tells whether the command exists (framework or app). */
    public function has(string $command): bool
    {
        return isset(self::COMMANDS[$command]) || $this->is_app_command($command);
    }

    /** Tells whether this is a command of the app (app/console/commands or a module). */
    public function is_app_command(string $command): bool
    {
        // A framework name is never an app command: answer without looking in the app folders.
        return !isset(self::COMMANDS[$command]) && isset($this->app_commands()['commands'][$command]);
    }

    /**
     * Tells whether the command may run on a schedule: the app's commands, and the
     * framework ones built for it (model:prune).
     */
    public function is_schedulable(string $command): bool
    {
        return in_array($command, self::SCHEDULABLE, true) || $this->is_app_command($command);
    }

    /** @return list<string> Every command: the framework's, then the app's. */
    public function commands(): array
    {
        return array_merge(array_keys(self::COMMANDS), array_keys($this->app_commands()['commands']));
    }

    /** @return list<string> The framework names. */
    public static function engine_commands(): array
    {
        return array_keys(self::COMMANDS);
    }

    /**
     * Returns the app commands and the warnings about the ones that cannot be used.
     *
     * @return array{commands: array<string, class-string<command>>, problems: list<string>}
     */
    public function app_commands(): array
    {
        return command_registry::discover(array_keys(self::COMMANDS));
    }

    /**
     * Tells whether the framework must be started before the command. App commands always need
     * it (database, config, queue).
     */
    public function requires_boot(string $command): bool
    {
        if (isset(self::COMMANDS[$command])) {
            return !in_array($command, self::WITHOUT_BOOT, true);
        }

        return $this->is_app_command($command);
    }

    /**
     * Runs the command in $argv and returns the exit code.
     *
     * No command, help, --help or -h: the whole help (code 0). An unknown command is an
     * error (code 1), so a typo in a deploy script does not go unnoticed. With --help or -h
     * after a framework command, only its usage is shown and nothing runs.
     */
    public function run(array $argv, output $out): int
    {
        $command = self::command_name($argv);

        if (in_array($command, ['', 'help', '--help', '-h'], true)) {
            $this->help($out);

            return 0;
        }

        if (!$this->has($command)) {
            return $this->unknown_command($command, $out);
        }

        // App commands show their own help (console\command).
        if (isset(self::COMMANDS[$command]) && array_intersect(['--help', '-h'], array_slice($argv, 2)) !== []) {
            $this->help_command($command, $out);

            return 0;
        }

        $class = self::COMMANDS[$command] ?? $this->app_commands()['commands'][$command];

        try {
            $instance = new $class();

            // App command: execute() reads the arguments and options and calls its handle().
            if ($instance instanceof command) {
                return $instance->execute($argv, $out);
            }

            return $instance->handle($argv, $out);
        } catch (\Throwable $e) {
            $out->error("ERROR {$command}: " . self::error_message($e));

            return 1;
        }
    }

    /**
     * Returns the error message for the terminal. A failed database connection has a generic message
     * (a page must not show the host and user); here the real reason is added.
     * Only on the terminal: a web panel that runs commands shows the generic message.
     *
     * @param string $sapi How PHP is running; another value only in tests.
     */
    public static function error_message(\Throwable $e, string $sapi = PHP_SAPI): string
    {
        $reason = $e->getPrevious();

        if ($sapi !== 'cli' || !$reason instanceof \PDOException || str_contains($e->getMessage(), $reason->getMessage())) {
            return $e->getMessage();
        }

        return $e->getMessage() . ' (' . $reason->getMessage() . ')';
    }

    /**
     * Tells whether migrate and db:seed must ask for --force. Any environment that is not a
     * development one counts as production (prod, staging, live, empty...). A project with no
     * 'environment' key at all is local, as in the is_local() helper.
     */
    public static function is_production(): bool
    {
        $environment = strtolower(trim((string) (config('system.environment') ?? 'local')));

        return !in_array($environment, ['local', 'testing', 'development', 'dev'], true);
    }

    private function unknown_command(string $command, output $out): int
    {
        $out->error("Unknown command: {$command}");

        // The command may exist but have a mistake in its class: show the warning.
        foreach ($this->app_commands()['problems'] as $problem) {
            $out->error('  ! ' . $problem);
        }

        $out->error('Run php mucrm to see every command.');

        return 1;
    }

    /** Shows the help of one framework command: its lines in the general help. */
    private function help_command(string $command, output $out): void
    {
        $help = output::buffer();
        $this->help($help);

        $lines   = [];
        $matched = false;

        foreach (array_column($help->lines(), 'text') as $line) {
            if (preg_match('/^  ' . preg_quote($command, '/') . '(?=\s|$)/', $line)) {
                $matched = true;
            } elseif (!$matched || !str_starts_with($line, '      ')) {
                // Lines with more space at the start continue the command above.
                $matched = false;
            }

            if ($matched) {
                $lines[] = $line;
            }
        }

        $out->line('Usage: php mucrm {command}');
        $out->line();

        foreach ($lines === [] ? ["  {$command}"] : $lines as $line) {
            $out->line($line);
        }
    }

    private function help(output $out): void
    {
        $out->line('MUCRM CLI');
        $out->line('Usage: php mucrm [command]');
        $out->line();
        $this->help_app($out);
        $out->line('Cache / queues');
        $out->line('  cache:compile');
        $out->line('  cache:clear [--all]           views and file cache; keeps batches, scheduler, idempotency and metrics in use (--all: those too)');
        $out->line('  cache:prune                   deletes only the cache files that have expired (once a day on cron)');
        $out->line('  cron:run');
        $out->line('  jobs:run [--queue=high,default]   processes up to 100 jobs and exits (cron every minute)');
        $out->line('  jobs:work [--queue=high,default] [--sleep=3] [--max-time=] [--memory=128] [--max-jobs=] [--stop-when-empty]');
        $out->line('                                long-running worker (supervisor/systemd); on SIGTERM it finishes the current job');
        $out->line('  jobs:failed [--limit=50]      jobs that failed for good');
        $out->line('  jobs:retry {id|all}           puts a failed job back on the queue');
        $out->line('  jobs:forget {id}              deletes one failed job');
        $out->line('  jobs:flush [--older=7d]       deletes failed jobs (all of them, or the older ones)');
        $out->line('  jobs:restart                  each jobs:work exits after the current job, and websocket:serve too (the supervisor starts another)');
        $out->line('  websocket:serve [--host=] [--port=8090] [--max-connections=]   keeps the browsers connected to receive notifications');
        $out->line('  docker [--publish-only]   starts Redis + the database from system.database.default (PHP stays on the machine)');
        $out->line();
        $out->line('Application');
        $out->line('  about                         version, environment, database, cache, folders and .env: what needs attention');
        $out->line('  key:generate [--show]         writes APP_KEY in .env (or app_key in config/system.php) when it is empty');
        $out->line('  key:rotate [--keep=N]         a new key; the current one moves to APP_PREVIOUS_KEYS and still reads what already exists');
        $out->line('  serve [--host=] [--port=8000] development server (public/ at http://127.0.0.1:8000)');
        $out->line('  storage:prepare               creates the storage folders and applies 775 (folders) and 664 (files)');
        $out->line('  assets:publish                copies theme and module assets into public/ (deploy)');
        $out->line('  assets:clear                  deletes the copies made by assets:publish');
        $out->line('  down [--secret[=value]] [--retry=60]   maintenance mode (the site answers 503)');
        $out->line('  up                            leaves maintenance mode');
        $out->line('  route:list [--name=admin.*] [--method=GET] [--path=/api*]');
        $out->line('  permission:list [--name=blog.*]  permissions, who receives them, and the file for each one');
        $out->line('  lang:list                       locales in engine/lang and lang/');
        $out->line('  lang:build                      optional: the same bundles Vite writes on npm run build/dev');
        $out->line('  lang:clear                      deletes language bundles in public/build and clears the cache');
        $out->line('  lang:publish [locale] [--force] stubs lang/{locale}/*.php (does not overwrite without --force)');
        $out->line();
        $out->line('Audit, LGPD and retention');
        $out->line('  publish:audits                migration for the audits table (auditable trait)');
        $out->line('  privacy:export {subject} [--output=]   file with the subject\'s data (personal_data)');
        $out->line('  privacy:anonymize {subject} [--force]  anonymizes the subject; without --force it only lists');
        $out->line('  model:prune [--model=] [--pretend] [--chunk=1000]   deletes what is past its deadline (prunable)');
        $out->line();
        $out->line('Customize (creates the file with the defaults; without it everything works the same)');
        $out->line('  publish:auth                  config/auth.php (login model, tokens and API IPs)');
        $out->line('  publish:storage               config/storage.php, if the project does not have one (the skeleton already ships it)');
        $out->line('  publish:permissions           app/permissions.php, if the project does not have one (the skeleton already ships it)');
        $out->line('  publish:security              config/security.php (CSP, HSTS and response headers)');
        $out->line('  publish:cors                  config/cors.php (origins that may call the API from another domain)');
        $out->line('  publish:rate-limits           app/http/rate_limits.php (named limiters: throttle:api)');
        $out->line('  publish:roles                 migration for database roles (roles, permission_role, role_user)');
        $out->line('  publish:remember              migration for "stay signed in" (make:auth already creates it)');
        $out->line();
        $out->line('Frontend');
        $out->line('  publish:inertia {vue|react}   Inertia on the active theme and config/inertia.php; writes the stack');
        $out->line('  publish:inertia --config      only config/inertia.php');
        $out->line('  publish:stack --vue --react --php [--theme=name] [--activate]   adds stacks to a theme of an existing project (creates the theme if needed)');
        $out->line('  publish:view {view}           copies a view into the active theme (blog.home, blog::Home, errors.404, errors)');
        $out->line();
        $out->line('Generators (they never overwrite; the stack comes from config/system.php)');
        $out->line('  make:module {name}                                  module with route, handler, view and permissions.php');
        $out->line('  make:model {name} [--module=]  [-m] [--prefix=] [--table=] [--uuid]');
        $out->line('  make:handler {Name} | {Folder/Name}  [--module=]   handler + the stack\'s view/page');
        $out->line('  make:handler {Folder/Name} --resource            CRUD: index/create/edit, one page per screen');
        $out->line('  make:middleware {name} [--alias=] [--module=]');
        $out->line('  make:job {name} [--module=]');
        $out->line('  make:event {name} [--alias=] [--module=]            event: event::dispatch(\'alias\')');
        $out->line('  make:listener {name} --event=alias [--queue] [--module=]   reacts to event::dispatch(\'alias\')');
        $out->line('  make:data {name} [--module=]');
        $out->line('  make:page {Name} | {Folder/Name}  [--module=]      view (php) or page (vue/react)');
        $out->line('  make:migration --create=table | add_x_to_users | --table=table  [--module=]');
        $out->line('  make:seeder {name} [--module=]');
        $out->line('  make:auth                                           login, register, logout, forgot password and email confirmation');
        $out->line('  make:command {name} [--command=group:action] [--module=]   app command on the CLI (schedulable)');
        $out->line('  make:mail {name} [--module=]                        email (class + view)');
        $out->line('  make:notification {name} [--module=]                notification with its email');
        $out->line('  make:test {name} [--unit]                           test in tests/feature (or tests/unit)');
        $out->line('  make:factory {model} [--module=] [--model=Class]    model factory (tests and seeders)');
        $out->line();
        $out->line('Migrations and seeders');
        $out->line('  migrate [--path=dir] [--seed] [--pretend] [--force]');
        $out->line('  migrate:rollback [--path=dir] [--step=1] [--pretend] [--force]');
        $out->line('  migrate:reset [--path=dir] [--pretend] [--force]');
        $out->line('  migrate:refresh [--path=dir] [--seed] [--pretend] [--force]');
        $out->line('  migrate:fresh [--path=dir] [--seed] [--pretend] [--force]');
        $out->line('  migrate:status');
        $out->line('  db:seed [--class=brand_seeder] [--force]   runs database/seeders/database_seeder.php');
    }

    /**
     * Prints the "App commands" part of the help: name, description, and the warnings.
     */
    private function help_app(output $out): void
    {
        $found = $this->app_commands();

        if ($found['commands'] === [] && $found['problems'] === []) {
            return;
        }

        $out->line('App commands');

        $width = max(array_map('strlen', array_keys($found['commands'])) ?: [0]);

        foreach ($found['commands'] as $name => $class) {
            $description = (string) ((new \ReflectionClass($class))->getDefaultProperties()['description'] ?? '');
            $out->line($description !== '' ? '  ' . str_pad($name, $width) . '   ' . $description : '  ' . $name);
        }

        foreach ($found['problems'] as $problem) {
            $out->line('  ! ' . $problem);
        }

        $out->line();
    }
}
