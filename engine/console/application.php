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
        'route:list'       => route_list_command::class,
        'permission:list'  => permission_list_command::class,
        'serve'            => serve_command::class,
        // Nomes anteriores à 2.3, mantidos para projetos e instaladores antigos.
        'inertia:install'  => publish_inertia_command::class,
        'inertia:publish'  => publish_inertia_command::class,
        'jobs:run'         => jobs_run_command::class,
        'key:generate'     => key_generate_command::class,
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
        'db:seed'          => db_seed_command::class,
        'migrate'          => migrate_command::class,
        'migrate:rollback' => migrate_command::class,
        'migrate:reset'    => migrate_command::class,
        'migrate:refresh'  => migrate_command::class,
        'migrate:fresh'    => migrate_command::class,
        'migrate:status'   => migrate_command::class,
    ];

    /**
     * Comandos que não precisam do engine (como no CLI original).
     * cache:clear precisa funcionar mesmo com configuração indisponível;
     * publish:*, make:page, make:module, make:auth e key:generate só geram arquivos, antes mesmo de o banco existir;
     * down e up só gravam ou apagam storage/framework/down; storage:prepare só mexe em storage;
     * assets:* só copiam ou apagam arquivos; serve só abre o servidor embutido.
     */
    private const WITHOUT_BOOT = [
        'cache:clear', 'key:generate', 'storage:prepare', 'assets:publish', 'assets:clear', 'serve', 'down', 'up', 'publish:inertia', 'publish:view', 'inertia:install', 'inertia:publish',
        'publish:storage', 'publish:auth', 'publish:permissions', 'publish:security',
        'make:page', 'make:module', 'make:auth',
    ];

    /** Nome do comando em um argv no formato do CLI (padrão: help). */
    public static function command_name(array $argv): string
    {
        return (string) ($argv[1] ?? 'help');
    }

    /** Indica se o comando existe. */
    public function has(string $command): bool
    {
        return isset(self::COMMANDS[$command]);
    }

    /** @return list<string> */
    public function commands(): array
    {
        return array_keys(self::COMMANDS);
    }

    /** Indica se o CLI deve inicializar o engine antes de executar o comando. */
    public function requires_boot(string $command): bool
    {
        return $this->has($command) && !in_array($command, self::WITHOUT_BOOT, true);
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

        $class = self::COMMANDS[$command];

        try {
            return (new $class())->handle($argv, $out);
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
        $out->line('Cache / filas');
        $out->line('  cache:compile');
        $out->line('  cache:clear');
        $out->line('  cron:run');
        $out->line('  jobs:run [--queue=nome]');
        $out->line('  docker [--publish-only]   sobe Redis + banco do system.database.default (PHP fica na máquina)');
        $out->line();
        $out->line('Aplicação');
        $out->line('  about                         versão, ambiente, banco, cache, pastas e .env: o que precisa de atenção');
        $out->line('  key:generate [--show]         gera a APP_KEY no .env (ou a app_key do config/system.php), se estiver vazia');
        $out->line('  serve [--host=] [--port=8000] servidor de desenvolvimento (public/ em http://127.0.0.1:8000)');
        $out->line('  storage:prepare               cria as pastas de storage e aplica 775 (pastas) e 664 (arquivos)');
        $out->line('  assets:publish                copia os assets de temas e módulos para public/ (deploy)');
        $out->line('  assets:clear                  apaga as cópias do assets:publish');
        $out->line('  down [--secret[=valor]] [--retry=60]   modo manutenção (o site responde 503)');
        $out->line('  up                            sai do modo manutenção');
        $out->line('  route:list [--name=admin.*] [--method=GET] [--path=/api*]');
        $out->line('  permission:list [--name=blog.*]  permissões, o que recebem e o arquivo de cada uma');
        $out->line();
        $out->line('Personalizar (cria o arquivo com os valores padrão; sem ele tudo funciona igual)');
        $out->line('  publish:auth                  config/auth.php (model do login, tokens e IPs da API)');
        $out->line('  publish:storage               config/storage.php, se o projeto não tiver (o skeleton já traz)');
        $out->line('  publish:permissions           app/permissions.php, se o projeto não tiver (o skeleton já traz)');
        $out->line('  publish:security              config/security.php (CSP, HSTS e cabeçalhos de resposta)');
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
        $out->line('  make:auth                                           login, cadastro e sair (/entrar, /cadastro, /sair)');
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
}
