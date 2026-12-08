<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{about_command, application};
use MUCRM\engine\core\config;
use MUCRM\engine\foundation\maintenance;

class about_test extends console_case
{
    /** @var array<string, mixed> */
    private array $saved = [];

    private const KEYS = [
        'system.environment', 'system.debug', 'system.app_key', 'system.database.default',
        'system.theme', 'storage.default',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::KEYS as $key) {
            $this->saved[$key] = config::get($key);
        }

        // Sem banco: o teste não tenta conectar.
        config::set('system.database.default', '');
        config::set('system.environment', 'production');
        config::set('system.debug', false);
        config::set('system.app_key', 'chave-de-teste');
        config::set('storage.default', 'public');

        @mkdir(base_path('storage'), 0777, true);
        @mkdir(base_path('public/uploads'), 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            config::set($key, $value);
        }

        maintenance::disable();
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} */
    private function about(string ...$args): array
    {
        return $this->run_command(about_command::class, 'about', ...$args);
    }

    public function test_healthy_project(): void
    {
        $this->put('.env.example', "APP_KEY=\nDB_HOST=\n");
        $this->put('.env', "APP_KEY=x\nDB_HOST=127.0.0.1\nEXTRA=1\n");

        [$code, $output] = $this->about();

        $this->assertSame(0, $code, $output);
        $this->assertMatchesRegularExpression('/^  Ambiente \.+ production$/m', $output);
        $this->assertMatchesRegularExpression('/^  Debug \.+ desligado$/m', $output);
        $this->assertMatchesRegularExpression('/^  Driver \.+ \(nenhum\)$/m', $output);
        $this->assertMatchesRegularExpression('/^  Disco de upload \.+ public$/m', $output);
        $this->assertMatchesRegularExpression('/^  storage\/ \.+ gravável$/m', $output);
        $this->assertMatchesRegularExpression('/^  public\/uploads\/ \.+ gravável$/m', $output);
        $this->assertMatchesRegularExpression('/^  Faltam do \.env\.example \.+ nenhuma$/m', $output);
        $this->assertStringEndsWith('Tudo certo.', $output);
    }

    public function test_lists_what_needs_attention(): void
    {
        $this->put('.env.example', "APP_KEY=\nDB_HOST=\nMAIL_HOST=\nAWS_BUCKET=\n");
        $this->put('.env', "APP_KEY=\nDB_HOST=127.0.0.1\n");
        config::set('system.app_key', '');
        config::set('system.debug', true);
        maintenance::enable();

        [$code, $output] = $this->about();

        $this->assertSame(0, $code, $output);
        $this->assertMatchesRegularExpression('/^  APP_KEY \.+ VAZIA$/m', $output);
        $this->assertMatchesRegularExpression('/^  Faltam do \.env\.example \.+ MAIL_HOST, AWS_BUCKET$/m', $output);
        $this->assertMatchesRegularExpression('/^  Manutenção \.+ LIGADA/m', $output);
        $this->assertStringContainsString("Atenção:\n", $output);
        $this->assertStringContainsString('  - debug ligado em produção: APP_DEBUG=false no .env', $output);
        $this->assertStringContainsString('  - o site está em manutenção: php mucrm up', $output);
        $this->assertStringContainsString('  - APP_KEY vazia: php mucrm key:generate', $output);
        $this->assertStringContainsString('  - faltam no .env as chaves MAIL_HOST, AWS_BUCKET (veja o .env.example)', $output);
    }

    public function test_missing_uploads_folder_is_created_on_the_first_upload(): void
    {
        config::set('storage.disks.public', ['driver' => 'local', 'root' => 'public/ab_uploads_test', 'url' => '/x']);

        [, $output] = $this->about();

        config::set('storage.disks.public', null);

        $this->assertMatchesRegularExpression('/^  public\/ab_uploads_test\/ \.+ criada no primeiro upload$/m', $output);
        $this->assertStringNotContainsString('ab_uploads_test/ não existe', $output);
    }

    public function test_r2_without_public_domain(): void
    {
        config::set('storage.default', 's3');
        config::set('storage.disks.s3', ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'auto', 'bucket' => 'loja',
            'endpoint' => 'https://conta.r2.cloudflarestorage.com']);

        [, $output] = $this->about();

        config::set('storage.disks.s3', null);

        $this->assertMatchesRegularExpression('/^  Disco de upload \.+ s3 \(S3, bucket loja\)$/m', $output);
        $this->assertStringContainsString('  - R2 sem AWS_URL: defina o domínio público do bucket', $output);
    }

    public function test_missing_env_file(): void
    {
        $this->put('.env.example', "APP_KEY=\n");

        [, $output] = $this->about();

        $this->assertMatchesRegularExpression('/^  Arquivo \.+ NÃO ENCONTRADO$/m', $output);
        $this->assertStringContainsString('  - sem .env: cp .env.example .env e ajuste os valores', $output);
    }

    public function test_command_is_registered_and_takes_no_arguments(): void
    {
        $this->assertTrue((new application())->has('about'));
        $this->assertTrue((new application())->requires_boot('about'));
        $this->assertSame(1, $this->about('--json')[0]);
    }
}
