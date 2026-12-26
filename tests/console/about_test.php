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
        'system.theme', 'system.url', 'storage.default',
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
        config::set('system.url', 'https://www.empresa.com.br');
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
        $this->assertMatchesRegularExpression('/^  Environment \.+ production$/m', $output);
        $this->assertMatchesRegularExpression('/^  Debug \.+ off$/m', $output);
        $this->assertMatchesRegularExpression('/^  Driver \.+ \(none\)$/m', $output);
        $this->assertMatchesRegularExpression('/^  Upload disk \.+ public$/m', $output);
        $this->assertMatchesRegularExpression('/^  storage\/ \.+ writable$/m', $output);
        $this->assertMatchesRegularExpression('/^  public\/uploads\/ \.+ writable$/m', $output);
        $this->assertMatchesRegularExpression('/^  Missing from \.env\.example \.+ none$/m', $output);
        $this->assertStringEndsWith('All good.', $output);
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
        $this->assertMatchesRegularExpression('/^  APP_KEY \.+ EMPTY$/m', $output);
        $this->assertMatchesRegularExpression('/^  Missing from \.env\.example \.+ MAIL_HOST, AWS_BUCKET$/m', $output);
        $this->assertMatchesRegularExpression('/^  Maintenance \.+ ON/m', $output);
        $this->assertStringContainsString("Attention:\n", $output);
        $this->assertStringContainsString('  - debug is on in production: APP_DEBUG=false in .env', $output);
        $this->assertStringContainsString('  - the site is in maintenance: php mucrm up', $output);
        $this->assertStringContainsString('  - APP_KEY is empty: php mucrm key:generate', $output);
        $this->assertStringContainsString('  - missing from .env: MAIL_HOST, AWS_BUCKET (see .env.example)', $output);
    }

    public function test_site_address_is_required_outside_local(): void
    {
        $saved   = config::get('system.url');
        $problem = '  - the site address is empty: APP_URL in .env';

        try {
            config::set('system.url', '');
            $this->assertStringContainsString($problem, $this->about()[1]);

            config::set('system.environment', 'staging');
            $this->assertStringContainsString($problem, $this->about()[1]);

            config::set('system.environment', 'local');
            $this->assertStringNotContainsString($problem, $this->about()[1]);

            config::set('system.environment', 'production');
            config::set('system.url', 'https://www.empresa.com.br');
            $this->assertStringNotContainsString($problem, $this->about()[1]);
        } finally {
            config::set('system.url', $saved);
        }
    }

    public function test_missing_uploads_folder_is_created_on_the_first_upload(): void
    {
        config::set('storage.disks.public', ['driver' => 'local', 'root' => 'public/ab_uploads_test', 'url' => '/x']);

        [, $output] = $this->about();

        config::set('storage.disks.public', null);

        $this->assertMatchesRegularExpression('/^  public\/ab_uploads_test\/ \.+ created on the first upload$/m', $output);
        $this->assertStringNotContainsString('ab_uploads_test/ does not exist', $output);
    }

    public function test_r2_without_public_domain(): void
    {
        config::set('storage.default', 's3');
        config::set('storage.disks.s3', ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'auto', 'bucket' => 'loja',
            'endpoint' => 'https://conta.r2.cloudflarestorage.com']);

        [, $output] = $this->about();

        config::set('storage.disks.s3', null);

        $this->assertMatchesRegularExpression('/^  Upload disk \.+ s3 \(S3, bucket loja\)$/m', $output);
        $this->assertStringContainsString('  - R2 without AWS_URL: set the bucket public domain', $output);
    }

    public function test_missing_env_file(): void
    {
        $this->put('.env.example', "APP_KEY=\n");

        [, $output] = $this->about();

        $this->assertMatchesRegularExpression('/^  File \.+ NOT FOUND$/m', $output);
        $this->assertStringContainsString('  - no .env: cp .env.example .env and adjust the values', $output);
    }

    public function test_command_is_registered_and_takes_no_arguments(): void
    {
        $this->assertTrue((new application())->has('about'));
        $this->assertTrue((new application())->requires_boot('about'));
        $this->assertSame(1, $this->about('--json')[0]);
    }
}
