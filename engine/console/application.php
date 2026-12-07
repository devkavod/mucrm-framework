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
        'cache:compile'    => cache_compile_command::class,
        'cache:clear'      => cache_clear_command::class,
        'cron:run'         => cron_run_command::class,
        'inertia:install'  => inertia_install_command::class,
        'inertia:publish'  => inertia_publish_command::class,
        'jobs:run'         => jobs_run_command::class,
        'make:migration'   => make_migration_command::class,
        'make:model'       => make_model_command::class,
        'make:handler'     => make_handler_command::class,
        'make:middleware'  => make_middleware_command::class,
        'make:job'         => make_job_command::class,
        'make:data'        => make_data_command::class,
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
     * inertia:install e inertia:publish só geram arquivos, antes mesmo de o banco existir.
     */
    private const WITHOUT_BOOT = ['cache:clear', 'inertia:install', 'inertia:publish'];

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
        $out->line();
        $out->line('Frontend');
        $out->line('  inertia:install {vue|react} [--theme=default] [--force]');
        $out->line('  inertia:publish --config [--force]   config/inertia.php (opcional)');
        $out->line();
        $out->line('Geradores (nomes viram snake_case: UserData → user_data)');
        $out->line('  make:model {nome} | modules/{mod} {nome}  [-m] [--prefix=] [--table=] [--no-uuid]');
        $out->line('  make:handler {nome} | {caminho} {nome}');
        $out->line('  make:middleware {nome} [--alias=]');
        $out->line('  make:job {nome}');
        $out->line('  make:data {nome}');
        $out->line('  make:migration --create=tabela | add_x_to_users | --table=tabela');
        $out->line();
        $out->line('Migrations');
        $out->line('  migrate [--path=dir] [--pretend] [--force]');
        $out->line('  migrate:rollback [--step=1] [--pretend] [--force]');
        $out->line('  migrate:reset [--pretend] [--force]');
        $out->line('  migrate:refresh [--pretend] [--force]');
        $out->line('  migrate:fresh [--pretend] [--force]');
        $out->line('  migrate:status');
    }
}
