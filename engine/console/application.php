<?php

namespace MUCRM\engine\console;

/**
 * Aplicação de console do MUCRM: lista única de comandos e execução.
 *
 * Usada pelo CLI tradicional (arquivo `mucrm`) e por quem executa comandos pelo
 * PHP web (MUCRM Studio). Cada comando é uma classe com:
 *
 *     public function handle(array $argv, output $out): int
 *
 * onde $argv segue o formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
 *
 * Os comandos do app (app/console/commands e app/modules/{modulo}/commands, classes que
 * estendem console\command) entram junto: ver command_registry. Um nome do framework
 * não pode ser usado pelo app.
 *
 * A aplicação NÃO inicializa o engine: o CLI chama autoload_runtime::boot() antes
 * (quando requires_boot() indica), e uma requisição web já tem o engine inicializado.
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
        'route:list'       => route_list_command::class,
        'permission:list'  => permission_list_command::class,
        'serve'            => serve_command::class,
        // Nomes anteriores à 2.3, mantidos para projetos e instaladores antigos.
        'inertia:install'  => publish_inertia_command::class,
        'inertia:publish'  => publish_inertia_command::class,
        'jobs:run'         => jobs_run_command::class,
        'jobs:work'        => jobs_work_command::class,
        'jobs:failed'      => jobs_failed_command::class,
        'jobs:retry'       => jobs_failed_command::class,
        'jobs:forget'      => jobs_failed_command::class,
        'jobs:flush'       => jobs_failed_command::class,
        'jobs:restart'     => jobs_restart_command::class,
        'key:generate'     => key_generate_command::class,
        'key:rotate'       => key_rotate_command::class,
        'storage:prepare'  => storage_prepare_command::class,
        'down'             => maintenance_command::class,
        'up'               => maintenance_command::class,
        'make:migration'   => make_migration_command::class,
        'make:model'       => make_model_command::class,
        'make:handler'     => make_handler_command::class,
        'make:middleware'  => make_middleware_command::class,
        'make:job'         => make_job_command::class,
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
     * Comandos do framework que o agendador pode pôr na fila (run_command_job).
     */
    private const SCHEDULABLE = ['model:prune'];

    /**
     * Comandos que não precisam do engine (como no CLI original).
     * cache:clear precisa funcionar mesmo com configuração indisponível;
     * publish:*, make:page, make:module, make:auth, key:generate e key:rotate só geram arquivos, antes mesmo de o banco existir;
     * jobs:restart só grava storage/framework/queue-restart;
     * down e up só gravam ou apagam storage/framework/down; storage:prepare só mexe em storage;
     * assets:* só copiam ou apagam arquivos; serve só abre o servidor embutido.
     */
    private const WITHOUT_BOOT = [
        'cache:clear', 'key:generate', 'key:rotate', 'jobs:restart', 'storage:prepare', 'assets:publish', 'assets:clear', 'serve', 'down', 'up', 'publish:inertia', 'publish:view', 'inertia:install', 'inertia:publish',
        'publish:storage', 'publish:auth', 'publish:permissions', 'publish:security', 'publish:cors', 'publish:rate-limits', 'publish:audits', 'publish:roles',
        'make:page', 'make:module', 'make:auth', 'make:command', 'make:mail', 'make:notification', 'make:test', 'make:factory',
    ];

    /** Nome do comando em um argv no formato do CLI (padrão: help). */
    public static function command_name(array $argv): string
    {
        return (string) ($argv[1] ?? 'help');
    }

    /** Indica se o comando existe (do framework ou do app). */
    public function has(string $command): bool
    {
        return isset(self::COMMANDS[$command]) || $this->is_app_command($command);
    }

    /** O comando é do app (app/console/commands ou de um módulo)? */
    public function is_app_command(string $command): bool
    {
        // Nome do framework nunca é do app; e não procura o app à toa.
        return !isset(self::COMMANDS[$command]) && isset($this->app_commands()['commands'][$command]);
    }

    /**
     * O comando pode rodar pelo agendador (run_command_job)? Os do app e os do
     * framework feitos para isso (model:prune).
     */
    public function is_schedulable(string $command): bool
    {
        return in_array($command, self::SCHEDULABLE, true) || $this->is_app_command($command);
    }

    /** @return list<string> Todos os comandos: os do framework e depois os do app. */
    public function commands(): array
    {
        return array_merge(array_keys(self::COMMANDS), array_keys($this->app_commands()['commands']));
    }

    /** @return list<string> Os nomes do framework. */
    public static function engine_commands(): array
    {
        return array_keys(self::COMMANDS);
    }

    /**
     * Comandos do app e os avisos da descoberta.
     *
     * @return array{commands: array<string, class-string<command>>, problems: list<string>}
     */
    public function app_commands(): array
    {
        return command_registry::discover(array_keys(self::COMMANDS));
    }

    /**
     * Indica se o CLI deve inicializar o engine antes de executar o comando. Comando do
     * app sempre inicializa (banco, config, fila).
     */
    public function requires_boot(string $command): bool
    {
        if (isset(self::COMMANDS[$command])) {
            return !in_array($command, self::WITHOUT_BOOT, true);
        }

        return $this->is_app_command($command);
    }

    /**
     * Executa o comando de $argv e devolve o código de saída.
     * Comando ausente ou desconhecido mostra a ajuda (código 0), como no CLI original.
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

            // Comando do app: a base lê argumentos e opções e chama o handle() dele.
            if ($instance instanceof command) {
                return $instance->execute($argv, $out);
            }

            return $instance->handle($argv, $out);
        } catch (\Throwable $e) {
            $out->error("ERRO {$command}: " . $e->getMessage());

            return 1;
        }
    }

    private function help(output $out): void
    {
        $out->line('MUCRM CLI');
        $out->line('Uso: php mucrm [comando]');
        $out->line();
        $this->help_app($out);
        $out->line('Cache / filas');
        $out->line('  cache:compile');
        $out->line('  cache:clear');
        $out->line('  cron:run');
        $out->line('  jobs:run [--queue=high,default]   processa até 100 jobs e sai (cron a cada minuto)');
        $out->line('  jobs:work [--queue=high,default] [--sleep=3] [--max-time=] [--memory=128] [--max-jobs=] [--stop-when-empty]');
        $out->line('                                worker de pé (supervisor/systemd); no SIGTERM termina o job atual');
        $out->line('  jobs:failed [--limit=50]      jobs que falharam de vez');
        $out->line('  jobs:retry {id|all}           devolve job falho à fila');
        $out->line('  jobs:forget {id}              apaga um job falho');
        $out->line('  jobs:flush [--older=7d]       apaga os jobs falhos (todos ou os mais antigos)');
        $out->line('  jobs:restart                  cada jobs:work sai depois do job atual (o supervisor sobe outro)');
        $out->line('  docker [--publish-only]   sobe Redis + banco do system.database.default (PHP fica na máquina)');
        $out->line();
        $out->line('Aplicação');
        $out->line('  about                         versão, ambiente, banco, cache, pastas e .env: o que precisa de atenção');
        $out->line('  key:generate [--show]         gera a APP_KEY no .env (ou a app_key do config/system.php), se estiver vazia');
        $out->line('  key:rotate [--keep=N]         chave nova; a atual vai para APP_PREVIOUS_KEYS e continua lendo o que já existe');
        $out->line('  serve [--host=] [--port=8000] servidor de desenvolvimento (public/ em http://127.0.0.1:8000)');
        $out->line('  storage:prepare               cria as pastas de storage e aplica 775 (pastas) e 664 (arquivos)');
        $out->line('  assets:publish                copia os assets de temas e módulos para public/ (deploy)');
        $out->line('  assets:clear                  apaga as cópias do assets:publish');
        $out->line('  down [--secret[=valor]] [--retry=60]   modo manutenção (o site responde 503)');
        $out->line('  up                            sai do modo manutenção');
        $out->line('  route:list [--name=admin.*] [--method=GET] [--path=/api*]');
        $out->line('  permission:list [--name=blog.*]  permissões, o que recebem e o arquivo de cada uma');
        $out->line();
        $out->line('Auditoria, LGPD e retenção');
        $out->line('  publish:audits                migration da tabela audits (trait auditable)');
        $out->line('  privacy:export {titular} [--output=]   arquivo com os dados do titular (personal_data)');
        $out->line('  privacy:anonymize {titular} [--force]  anonimiza o titular; sem --force só lista');
        $out->line('  model:prune [--model=] [--pretend] [--chunk=1000]   apaga o que passou do prazo (prunable)');
        $out->line();
        $out->line('Personalizar (cria o arquivo com os valores padrão; sem ele tudo funciona igual)');
        $out->line('  publish:auth                  config/auth.php (model do login, tokens e IPs da API)');
        $out->line('  publish:storage               config/storage.php, se o projeto não tiver (o skeleton já traz)');
        $out->line('  publish:permissions           app/permissions.php, se o projeto não tiver (o skeleton já traz)');
        $out->line('  publish:security              config/security.php (CSP, HSTS e cabeçalhos de resposta)');
        $out->line('  publish:cors                  config/cors.php (origens que podem chamar a API de outro domínio)');
        $out->line('  publish:rate-limits           app/http/rate_limits.php (limitadores com nome: throttle:api)');
        $out->line('  publish:roles                 migration dos papéis no banco (roles, permission_role, role_user)');
        $out->line();
        $out->line('Frontend');
        $out->line('  publish:inertia {vue|react}   Inertia no tema ativo e config/inertia.php; grava a stack');
        $out->line('  publish:inertia --config      só o config/inertia.php');
        $out->line('  publish:view {view}           copia uma view para o tema ativo (blog.home, blog::Home, errors.404, errors)');
        $out->line();
        $out->line('Geradores (nunca sobrescrevem; a stack vem de config/system.php)');
        $out->line('  make:module {nome}                                  módulo com rota, handler, view e permissions.php');
        $out->line('  make:model {nome} [--module=]  [-m] [--prefix=] [--table=] [--no-uuid]');
        $out->line('  make:handler {Nome} | {Pasta/Nome}  [--module=]   handler + view/página da stack');
        $out->line('  make:handler {Pasta/Nome} --resource            cadastro: index/create/edit, uma página por tela');
        $out->line('  make:middleware {nome} [--alias=] [--module=]');
        $out->line('  make:job {nome} [--module=]');
        $out->line('  make:data {nome} [--module=]');
        $out->line('  make:page {Nome} | {Pasta/Nome}  [--module=]      view (php) ou página (vue/react)');
        $out->line('  make:migration --create=tabela | add_x_to_users | --table=tabela  [--module=]');
        $out->line('  make:seeder {nome} [--module=]');
        $out->line('  make:auth                                           login, cadastro, sair, esqueci a senha e confirmação de e-mail');
        $out->line('  make:command {nome} [--command=grupo:acao] [--module=]   comando do app no CLI (agendável)');
        $out->line('  make:mail {nome} [--module=]                        e-mail (classe + view)');
        $out->line('  make:notification {nome} [--module=]                notificação com o e-mail dela');
        $out->line('  make:test {nome} [--unit]                           teste em tests/feature (ou tests/unit)');
        $out->line('  make:factory {model} [--module=]                    factory do model (testes e seeders)');
        $out->line();
        $out->line('Migrations e seeders');
        $out->line('  migrate [--path=dir] [--seed] [--pretend] [--force]');
        $out->line('  migrate:rollback [--step=1] [--pretend] [--force]');
        $out->line('  migrate:reset [--pretend] [--force]');
        $out->line('  migrate:refresh [--seed] [--pretend] [--force]');
        $out->line('  migrate:fresh [--seed] [--pretend] [--force]');
        $out->line('  migrate:status');
        $out->line('  db:seed [--class=brand_seeder] [--force]   roda database/seeders/database_seeder.php');
    }

    /**
     * Seção "Comandos do app" da ajuda: nome e descrição, e os avisos da descoberta.
     */
    private function help_app(output $out): void
    {
        $found = $this->app_commands();

        if ($found['commands'] === [] && $found['problems'] === []) {
            return;
        }

        $out->line('Comandos do app');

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
