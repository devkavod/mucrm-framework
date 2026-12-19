<?php

namespace MUCRM\engine\console;

/**
 * MUCRM console application: one command list, and the runner.
 *
 * Used by the traditional CLI (the `mucrm` file) and by whoever runs commands from
 * web PHP (MUCRM Studio). Each command is a class with:
 *
 *     public function handle(array $argv, output $out): int
 *
 * where $argv follows the CLI shape: [0 => 'mucrm', 1 => command, 2.. => arguments].
 *
 * App commands (app/console/commands and app/modules/{modulo}/commands, classes that
 * extend console\command) are included: see command_registry. A framework name
 * cannot be used by the app.
 *
 * The application does NOT boot the engine: the CLI calls autoload_runtime::boot()
 * first (when requires_boot() says so), and a web request already has the engine up.
 */
final class application
{
    /** @var array<string, class-string> */
    private const COMMANDS = [
        'about'            => about_command::class,
        'assets:publish'   => assets_publish_command::class,
        'assets:clear'     => assets_clear_command::class,
        'cache:compile'    => cache_compile_command::class,
        'cache:clear'      => cache_clear_command::class,
        'cron:run'         => cron_run_command::class,
        'docker'           => docker_command::class,
        'publish:inertia'  => publish_inertia_command::class,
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
        // Names from before 2.3, kept for old projects and installers.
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
     * Framework commands the scheduler may put on the queue (run_command_job).
     */
    private const SCHEDULABLE = ['model:prune'];

    /**
     * Commands that don't need the engine (as in the original CLI).
     * cache:clear has to work even when config is unavailable;
     * publish:*, make:page, make:module, make:auth, key:generate and key:rotate only write files, even before the database exists;
     * jobs:restart only writes storage/framework/queue-restart;
     * down and up only write or delete storage/framework/down; storage:prepare only touches storage;
     * assets:* only copy or delete files; serve only starts the built-in server.
     */
    private const WITHOUT_BOOT = [
        'cache:clear', 'key:generate', 'key:rotate', 'jobs:restart', 'storage:prepare', 'assets:publish', 'assets:clear', 'serve', 'down', 'up', 'publish:inertia', 'publish:view', 'inertia:install', 'inertia:publish',
        'publish:storage', 'publish:auth', 'publish:permissions', 'publish:security', 'publish:cors', 'publish:rate-limits', 'publish:audits', 'publish:roles', 'publish:remember',
        'make:page', 'make:module', 'make:auth', 'make:command', 'make:mail', 'make:notification', 'make:event', 'make:test', 'make:factory',
    ];

    /** Command name from a CLI-style argv (default: help). */
    public static function command_name(array $argv): string
    {
        return (string) ($argv[1] ?? 'help');
    }

    /** Whether the command exists (framework or app). */
    public function has(string $command): bool
    {
        return isset(self::COMMANDS[$command]) || $this->is_app_command($command);
    }

    /** Is this an app command (app/console/commands or a module)? */
    public function is_app_command(string $command): bool
    {
        // A framework name is never an app command, and we don't go looking in the app for nothing.
        return !isset(self::COMMANDS[$command]) && isset($this->app_commands()['commands'][$command]);
    }

    /**
     * Can the scheduler run this command (run_command_job)? App commands, and the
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
     * App commands and the warnings from discovery.
     *
     * @return array{commands: array<string, class-string<command>>, problems: list<string>}
     */
    public function app_commands(): array
    {
        return command_registry::discover(array_keys(self::COMMANDS));
    }

    /**
     * Whether the CLI should boot the engine before running the command. An app
     * command always boots (database, config, queue).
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
     * A missing or unknown command shows the help (code 0), as the original CLI did.
     */
    public function run(array $argv, output $out): int
    {
        $command = self::command_name($argv);

        if (!$this->has($command)) {
            $this->help($out);

            return 0;
        }

        $class = self::COMMANDS[$command] ?? $this->app_commands()['commands'][$command];

        try {
            $instance = new $class();

            // App command: the base reads arguments and options and calls its handle().
            if ($instance instanceof command) {
                return $instance->execute($argv, $out);
            }

            return $instance->handle($argv, $out);
        } catch (\Throwable $e) {
            $out->error("ERROR {$command}: " . $e->getMessage());

            return 1;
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
        $out->line('  cache:clear');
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
        $out->line('  publish:view {view}           copies a view into the active theme (blog.home, blog::Home, errors.404, errors)');
        $out->line();
        $out->line('Generators (they never overwrite; the stack comes from config/system.php)');
        $out->line('  make:module {name}                                  module with route, handler, view and permissions.php');
        $out->line('  make:model {name} [--module=]  [-m] [--prefix=] [--table=] [--no-uuid]');
        $out->line('  make:handler {Name} | {Folder/Name}  [--module=]   handler + the stack\'s view/page');
        $out->line('  make:handler {Folder/Name} --resource            CRUD: index/create/edit, one page per screen');
        $out->line('  make:middleware {name} [--alias=] [--module=]');
        $out->line('  make:job {name} [--module=]');
        $out->line('  make:event {name} [--alias=] [--module=]            event: event::dispatch(\'alias\')');
        $out->line('  make:data {name} [--module=]');
        $out->line('  make:page {Name} | {Folder/Name}  [--module=]      view (php) or page (vue/react)');
        $out->line('  make:migration --create=table | add_x_to_users | --table=table  [--module=]');
        $out->line('  make:seeder {name} [--module=]');
        $out->line('  make:auth                                           login, register, logout, forgot password and email confirmation');
        $out->line('  make:command {name} [--command=group:action] [--module=]   app command on the CLI (schedulable)');
        $out->line('  make:mail {name} [--module=]                        email (class + view)');
        $out->line('  make:notification {name} [--module=]                notification with its email');
        $out->line('  make:test {name} [--unit]                           test in tests/feature (or tests/unit)');
        $out->line('  make:factory {model} [--module=]                    model factory (tests and seeders)');
        $out->line();
        $out->line('Migrations and seeders');
        $out->line('  migrate [--path=dir] [--seed] [--pretend] [--force]');
        $out->line('  migrate:rollback [--step=1] [--pretend] [--force]');
        $out->line('  migrate:reset [--pretend] [--force]');
        $out->line('  migrate:refresh [--seed] [--pretend] [--force]');
        $out->line('  migrate:fresh [--seed] [--pretend] [--force]');
        $out->line('  migrate:status');
        $out->line('  db:seed [--class=brand_seeder] [--force]   runs database/seeders/database_seeder.php');
    }

    /**
     * The "App commands" section of the help: name and description, plus discovery warnings.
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
