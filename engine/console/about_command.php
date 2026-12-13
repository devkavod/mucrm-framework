<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\foundation\{health, maintenance};
use MUCRM\engine\support\{env, stack, storage};

/**
 * about — o retrato do projeto nesta máquina, para achar erro de servidor rápido.
 *
 *   php mucrm about
 *
 * Mostra versão, ambiente, debug, tema, stack, banco (e se ele conecta), cache, modo
 * manutenção, disco de upload, pastas graváveis e o .env (APP_KEY e as chaves do
 * .env.example que faltam). No fim, lista o que precisa de atenção.
 *
 * Só lê: não muda nada no projeto.
 */
final class about_command
{
    private const LABEL_WIDTH = 26;

    /** @var list<string> O que precisa de atenção (mostrado no fim). */
    private array $problems = [];

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        if (count($argv) > 2) {
            $out->error('Uso: php mucrm about');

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
            $out->line('Tudo certo.');

            return 0;
        }

        $out->line('Atenção:');

        foreach ($this->problems as $problem) {
            $out->line("  - {$problem}");
        }

        return 0;
    }

    private function application(output $out): void
    {
        $environment = (string) (config('system.environment') ?: 'production');
        $debug       = (bool) config('system.debug');

        $this->section($out, 'Aplicação');
        $this->row($out, 'Nome', (string) (config('app.server.name') ?: 'MUCRM'));
        $this->row($out, 'MUCRM', $this->version());
        $this->row($out, 'PHP', PHP_VERSION);
        $this->row($out, 'Ambiente', $environment);
        $this->row($out, 'Debug', $debug ? 'ligado' : 'desligado');
        $this->row($out, 'URL', (string) (config('system.url') ?: '(automática)'));
        $this->row($out, 'Fuso horário', (string) (config('system.timezone') ?: date_default_timezone_get()));
        $this->row($out, 'Tema', (string) (config('system.theme') ?: 'default'));
        $this->row($out, 'Stack', stack::current());

        if ($debug && $environment === 'production') {
            $this->problems[] = 'debug ligado em produção: APP_DEBUG=false no .env';
        }
    }

    private function database(output $out): void
    {
        $driver = (string) config('system.database.default');

        $this->section($out, 'Banco');

        if ($driver === '') {
            $this->row($out, 'Driver', '(nenhum)');

            return;
        }

        $connection = (array) config("system.database.{$driver}.connection", []);
        $host       = (string) ($connection['host'] ?? '');
        $port       = (string) ($connection['port'] ?? '');

        $this->row($out, 'Driver', $driver);
        $this->row($out, 'Banco', ($connection['database'] ?? '') . ' em ' . $host . ($port !== '' ? ":{$port}" : ''));

        $result = health::database();

        if ($result === true) {
            $this->row($out, 'Conexão', 'ok');

            return;
        }

        $this->row($out, 'Conexão', 'FALHOU');
        $this->problems[] = "o banco não conecta: {$result}";
    }

    private function cache(output $out): void
    {
        $compiled = is_file(kernel::base_path('storage/framework/cache/config.php'));
        $down     = maintenance::active();

        $this->section($out, 'Cache e manutenção');
        $this->row($out, 'Cache compilado', $compiled ? 'sim (depois de mudar config ou .env: cache:clear)' : 'não');
        $this->row($out, 'Manutenção', $down ? 'LIGADA (php mucrm up)' : 'desligada');

        if ($down) {
            $this->problems[] = 'o site está em manutenção: php mucrm up';
        }
    }

    private function files(output $out): void
    {
        $this->section($out, 'Arquivos');

        try {
            $disk   = storage::default_disk();
            $config = storage::disk($disk);
        } catch (\Throwable $e) {
            $this->row($out, 'Disco de upload', 'ERRO');
            $this->problems[] = $e->getMessage();

            return;
        }

        $this->row($out, 'Disco de upload', $disk . ($config['driver'] === 's3' ? ' (S3, bucket ' . ($config['bucket'] ?? '') . ')' : ''));
        $this->row($out, 'URL dos uploads', storage::base_url($disk) ?: '(não é público)');

        // O R2 não entrega arquivos pelo endereço da API: precisa do domínio público.
        if ($config['driver'] === 's3' && (string) ($config['url'] ?? '') === ''
            && str_contains((string) ($config['endpoint'] ?? ''), 'r2.cloudflarestorage.com')) {
            $this->problems[] = 'R2 sem AWS_URL: defina o domínio público do bucket (domínio próprio ou r2.dev), senão as imagens não abrem';
        }

        $this->writable($out, 'storage');

        if ($config['driver'] === 'local') {
            $this->uploads_folder($out, trim((string) ($config['root'] ?? 'public/uploads'), '/'));
        }
    }

    /**
     * A pasta do disco local nasce no primeiro upload (o storage cria): ausente está certo,
     * desde que a pasta acima dela aceite escrita.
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
            $this->row($out, "{$folder}/", 'criada no primeiro upload');

            return;
        }

        $this->row($out, "{$folder}/", 'SEM PERMISSÃO PARA CRIAR');
        $this->problems[] = "o PHP não consegue criar {$folder}/: dê permissão de escrita em " . ($parent === '.' ? 'raiz do projeto' : "{$parent}/");
    }

    /** Linha "pasta/ ... gravável"; pasta ausente ou sem permissão entra nos problemas. */
    private function writable(output $out, string $folder): void
    {
        $path = kernel::base_path($folder);

        if (!is_dir($path)) {
            $this->row($out, "{$folder}/", 'NÃO EXISTE');
            $this->problems[] = "a pasta {$folder}/ não existe: php mucrm storage:prepare";

            return;
        }

        if (!is_writable($path)) {
            $this->row($out, "{$folder}/", 'SEM PERMISSÃO DE ESCRITA');
            $this->problems[] = "{$folder}/ sem permissão de escrita para o usuário do PHP: php mucrm storage:prepare";

            return;
        }

        $this->row($out, "{$folder}/", 'gravável');
    }

    private function env_file(output $out): void
    {
        $envPath     = kernel::base_path('.env');
        $examplePath = kernel::base_path('.env.example');
        $hasEnv      = is_file($envPath);

        $this->section($out, '.env');

        if (!$hasEnv && !is_file($examplePath)) {
            $this->row($out, 'Arquivo', '(o projeto não usa .env)');

            return;
        }

        $this->row($out, 'Arquivo', $hasEnv ? 'encontrado' : 'NÃO ENCONTRADO');

        if (!$hasEnv) {
            $this->problems[] = 'sem .env: cp .env.example .env e ajuste os valores';
        }

        $hasKey = (string) config('system.app_key') !== '';
        $this->row($out, 'APP_KEY', $hasKey ? 'definida' : 'VAZIA');

        if (!$hasKey) {
            $this->problems[] = 'APP_KEY vazia: php mucrm key:generate';
        }

        // Chaves anteriores (key:rotate): só leem; quando tudo foi regravado, podem sair.
        $previous = \MUCRM\engine\support\app_key::previous();

        if ($previous !== []) {
            $this->row($out, 'Chaves anteriores', (string) count($previous) . (in_array(\MUCRM\engine\support\app_key::legacy(), $previous, true) ? ' (inclui legacy)' : ''));
        }

        if (!$hasEnv || !is_file($examplePath)) {
            return;
        }

        $missing = array_keys(array_diff_key(
            env::parse((string) file_get_contents($examplePath)),
            env::parse((string) file_get_contents($envPath))
        ));

        $this->row($out, 'Faltam do .env.example', $missing === [] ? 'nenhuma' : implode(', ', $missing));

        if ($missing !== []) {
            $this->problems[] = 'faltam no .env as chaves ' . implode(', ', $missing) . ' (veja o .env.example)';
        }
    }

    /** Versão do framework instalada pelo Composer. */
    private function version(): string
    {
        try {
            return (string) \Composer\InstalledVersions::getPrettyVersion('devkavod/mucrm-framework');
        } catch (\Throwable) {
            return 'desconhecida';
        }
    }

    private function section(output $out, string $title): void
    {
        $out->line();
        $out->line($title);
    }

    /** "  Nome ............ valor" */
    private function row(output $out, string $label, string $value): void
    {
        $dots = max(2, self::LABEL_WIDTH - mb_strlen($label));

        $out->line('  ' . $label . ' ' . str_repeat('.', $dots) . ' ' . $value);
    }
}
