<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{application, publish_file_command};

class publish_file_test extends console_case
{
    /** @return array{0: int, 1: string} */
    private function publish(string $command): array
    {
        return $this->run_command(publish_file_command::class, $command);
    }

    /** O arquivo publicado é PHP válido e devolve um array. */
    private function load(string $relative): array
    {
        exec('php -l ' . escapeshellarg(base_path($relative)), $lint, $status);
        $this->assertSame(0, $status, implode("\n", $lint));

        $values = require base_path($relative);
        $this->assertIsArray($values);

        return $values;
    }

    public function test_storage_publishes_the_default_disk(): void
    {
        [$code, $output] = $this->publish('publish:storage');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('created  config/storage.php', $output);

        // Os mesmos valores do padrão do engine: publicar não muda nada.
        $storage = $this->load('config/storage.php');
        $this->assertSame('public', $storage['default']);
        $this->assertSame(['driver' => 'local', 'root' => 'public/uploads', 'url' => '/uploads'], $storage['disks']['public']);

        // Disco privado e S3 já vêm prontos; as chaves do S3 saem do .env (aqui, sem .env).
        $this->assertSame(['driver' => 'local', 'root' => 'storage/app'], $storage['disks']['private']);
        $this->assertSame('s3', $storage['disks']['s3']['driver']);
        $this->assertSame('us-east-1', $storage['disks']['s3']['region']);
        $this->assertNull($storage['disks']['s3']['endpoint']);
        $this->assertStringContainsString("env('AWS_ACCESS_KEY_ID', '')", $this->read('config/storage.php'));
    }

    public function test_auth_publishes_the_engine_defaults(): void
    {
        [$code, $output] = $this->publish('publish:auth');

        $this->assertSame(0, $code, $output);

        $this->assertSame([
            'model'                      => \MUCRM\shared\models\user::class,
            'allowed'                    => ['*'],
            'token_prefix'               => 'mcrm_',
            'token_bytes'                => 40,
            'login_token_name'           => 'login',
            'login_token_ttl_days'       => null,
            'cache_store'                => 'api_tokens',
            'cache_ttl_minutes'          => 5,
            'last_used_throttle_minutes' => 5,
            'revoke_tokens_on_password_change' => true,
            'password'                   => \MUCRM\engine\auth\password_policy::DEFAULTS,
            'passwords'                  => ['table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 60],
            'remember'                   => ['table' => 'remember_tokens', 'days' => 30, 'cookie' => 'mucrm_remember'],
            'verification'               => ['expire' => 60],
            'roles_cache_minutes'        => 60,
        ], $this->load('config/auth.php'));
    }

    public function test_remember_publishes_the_migration_once(): void
    {
        [$code, $output] = $this->publish('publish:remember');

        $this->assertSame(0, $code, $output);
        $files = glob(base_path('database/migrations') . '/*_create_remember_tokens_table.php') ?: [];
        $this->assertCount(1, $files);
        $this->assertStringContainsString('php mucrm migrate', $output);
        $this->assertStringContainsString("schema::create_if_not_exists('remember_tokens'", (string) file_get_contents($files[0]));

        [$code, $output] = $this->publish('publish:remember');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('already has the migration', $output);

        $app = new application();
        $this->assertTrue($app->has('publish:remember'));
        $this->assertFalse($app->requires_boot('publish:remember'));
    }

    public function test_permissions_starts_empty_with_examples(): void
    {
        [$code, $output] = $this->publish('publish:permissions');

        $this->assertSame(0, $code, $output);
        $this->assertSame([], $this->load('app/permissions.php'));
        $this->assertStringContainsString("// 'admin.access' => fn (user \$user)", $this->read('app/permissions.php'));
    }

    public function test_security_publishes_headers_defaults(): void
    {
        [$code, $output] = $this->publish('publish:security');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('created  config/security.php', $output);

        $security = $this->load('config/security.php');
        $this->assertTrue($security['headers']['enabled']);
        $this->assertIsArray($security['headers']['csp']);
        $this->assertFalse($security['headers']['csp']['enabled']);
        $this->assertSame('enforce', $security['headers']['csp']['mode']);
        $this->assertNull($security['headers']['csp']['policy']);
        $this->assertSame(31536000, $security['headers']['hsts']['max_age']);
        $this->assertSame('nosniff', $security['headers']['x_content_type_options']);
    }

    public function test_never_overwrites(): void
    {
        $this->put('config/storage.php', "<?php return ['default' => 's3'];\n");

        [$code, $output] = $this->publish('publish:storage');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('config/storage.php', $output);
        $this->assertStringContainsString('No file was changed.', $output);
        $this->assertSame("<?php return ['default' => 's3'];\n", $this->read('config/storage.php'));
    }

    public function test_commands_are_registered_and_do_not_boot(): void
    {
        $app = new application();

        foreach (array_keys(publish_file_command::FILES) as $command) {
            $this->assertTrue($app->has($command), $command);
            $this->assertFalse($app->requires_boot($command), $command);
        }
    }
}
