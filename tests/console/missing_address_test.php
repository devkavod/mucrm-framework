<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{migrate_command, output};
use MUCRM\engine\core\config;
use MUCRM\Tests\support\{any_database, temp_project};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Os comandos do deploy avisam quando o servidor está sem APP_URL, e não param por isso. */
class missing_address_test extends TestCase
{
    use any_database {
        tearDown as private drop_database;
    }

    private const WARNING = 'WARNING: APP_URL is empty in .env.';

    private string $root = '';

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = ['system.url' => config::get('system.url'), 'system.environment' => config::get('system.environment')];
    }

    protected function tearDown(): void
    {
        $this->drop_database();

        foreach ($this->saved as $key => $value) {
            config::set($key, $value);
        }

        if ($this->root !== '') {
            temp_project::remove($this->root);
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function sites(): array
    {
        return [
            'servidor sem endereço'  => ['production', '', true],
            'homologação'            => ['staging', '', true],
            'servidor com endereço'  => ['production', 'https://www.empresa.com.br', false],
            'máquina de quem programa' => ['local', '', false],
        ];
    }

    #[DataProvider('sites')]
    public function test_cache_compile(string $environment, string $url, bool $warns): void
    {
        $this->root = temp_project::create('mucrm_url_', [
            'config/system.php' => "<?php return ['environment' => '{$environment}', 'url' => '{$url}', 'app_key' => '" . str_repeat('a', 64) . "'];\n",
        ]);

        [$code, $out, $err] = temp_project::cli($this->root, ['cache:compile']);

        $this->assertSame(0, $code, $out . $err);
        $this->assertSame($warns, str_contains($out, self::WARNING), $out);
    }

    #[DataProvider('sites')]
    public function test_migrate(string $environment, string $url, bool $warns): void
    {
        $this->open('mysql', 'url');
        $this->root = temp_project::create('mucrm_url_', ['migrations/.gitkeep' => '']);
        config::set('system.environment', $environment);
        config::set('system.url', $url);

        $out  = output::buffer();
        $code = (new migrate_command())->handle(['mucrm', 'migrate', '--force', '--path=' . $this->root . '/migrations'], $out);
        $text = json_encode($out->lines(), JSON_UNESCAPED_SLASHES);

        $this->assertSame(0, $code, $text);
        $this->assertSame($warns, str_contains($text, self::WARNING), $text);
    }
}
