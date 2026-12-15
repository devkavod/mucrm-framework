<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\support\lang_compiler;
use MUCRM\engine\support\translator;
use PHPUnit\Framework\TestCase;

/**
 * lang_compiler: discovery, build, hash skip, UTF-8, nest, invalid locale, isolation.
 */
class lang_compiler_test extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        translator::flush();

        $this->root = temp_project::create('mucrm_langc_', [
            'config/system.php' => <<<'PHP'
<?php

return [
    'theme'            => 'default',
    'stack'            => 'php',
    'url'              => 'http://127.0.0.1',
    'app_key'          => 'chave-do-teste-de-lang-0123456789abcdef',
    'environment'      => 'local',
    'debug'            => false,
    'timezone'         => 'America/Sao_Paulo',
    'locale'           => 'pt_BR',
    'fallback_locale'  => 'en',
    'log'              => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'            => ['default' => 'file'],
    'database'         => [
        'default' => 'mysql',
        'mysql'   => ['connection' => [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306',
            'database' => 'nao_usado', 'username' => 'root', 'password' => '',
        ]],
    ],
];
PHP,
            'app/permissions.php' => "<?php return [];\n",
            'routes/web.php' => "<?php\n",
            'themes/default/.gitkeep' => '',
            'lang/pt_BR/app.php' => "<?php return ['hello' => 'Olá', 'nested' => ['deep' => 'fundo']];\n",
            'lang/pt_BR/extra.json' => json_encode(['greet' => 'Bom dia', 'emoji' => 'café ☕'], JSON_UNESCAPED_UNICODE),
            'lang/en/app.php' => "<?php return ['hello' => 'Hello'];\n",
        ]);
    }

    protected function tearDown(): void
    {
        translator::flush();

        if ($this->root !== '' && is_dir($this->root)) {
            temp_project::remove($this->root);
        }

        parent::tearDown();
    }

    public function test_lang_list_and_build_via_cli(): void
    {
        [$code, $out] = temp_project::cli($this->root, ['lang:list']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('pt_BR', $out);
        $this->assertStringContainsString('en', $out);
        $this->assertStringNotContainsString('bad', $out);

        [$code, $out] = temp_project::cli($this->root, ['lang:build']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('compilado', $out);

        $manifestPath = $this->root . '/public/build/lang/manifest.json';
        $this->assertFileExists($manifestPath);

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertIsArray($manifest);
        $this->assertArrayHasKey('pt_BR', $manifest);
        $this->assertArrayHasKey('en', $manifest);

        $this->assertStringStartsWith('assets/lang/', $manifest['pt_BR']['file']);
        $ptFile = $this->root . '/public/build/' . $manifest['pt_BR']['file'];
        $this->assertFileExists($ptFile);
        $body = (string) file_get_contents($ptFile);
        $this->assertStringStartsWith('export default {', $body);
        $this->assertStringContainsString('Olá', $body);
        $this->assertStringContainsString('café ☕', $body);
        $this->assertStringContainsString('"deep":"fundo"', $body);
        $this->assertStringContainsString('"extra"', $body);
    }

    public function test_build_skips_unchanged_hash(): void
    {
        [$code] = temp_project::cli($this->root, ['lang:build']);
        $this->assertSame(0, $code);

        [$code, $out] = temp_project::cli($this->root, ['lang:build']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('inalterado', $out);
        $this->assertStringNotContainsString('compilado: pt_BR', $out);
    }

    public function test_lang_clear_removes_bundles(): void
    {
        temp_project::cli($this->root, ['lang:build']);
        $this->assertDirectoryExists($this->root . '/public/build/lang');
        $this->assertDirectoryExists($this->root . '/public/build/assets/lang');

        [$code, $out] = temp_project::cli($this->root, ['lang:clear']);
        $this->assertSame(0, $code, $out);
        clearstatcache(true, $this->root . '/public/build/lang');
        clearstatcache(true, $this->root . '/public/build/assets/lang');
        $this->assertDirectoryDoesNotExist($this->root . '/public/build/lang');
        $this->assertDirectoryDoesNotExist($this->root . '/public/build/assets/lang');
        $this->assertStringContainsString('apagados', $out);
    }

    public function test_export_json_and_lang_php_bridge(): void
    {
        $prop = new \ReflectionProperty(\MUCRM\engine\core\kernel::class, 'base_path');
        $prop->setAccessible(true);
        $previous = $prop->getValue();
        $prop->setValue(null, str_replace('\\', '/', $this->root));

        try {
            translator::flush();
            $json = lang_compiler::export_json();
            $data = json_decode($json, true);
            $this->assertIsArray($data);
            $this->assertArrayHasKey('pt_BR', $data);
            $this->assertSame('Olá', $data['pt_BR']['app']['hello']);
            $this->assertSame('café ☕', $data['pt_BR']['extra']['emoji']);
        } finally {
            $prop->setValue(null, $previous);
            translator::flush();
        }

        $script = dirname(__DIR__, 2) . '/resources/js/lang.php';
        $command = [PHP_BINARY, $script, $this->root];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, getenv());
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $this->assertSame(0, $code, $err);
        $parsed = json_decode(trim($out), true);
        $this->assertIsArray($parsed);
        $this->assertArrayHasKey('en', $parsed);
        $this->assertSame('Hello', $parsed['en']['app']['hello']);
    }

    public function test_new_locale_folder_is_discovered_automatically(): void
    {
        mkdir($this->root . '/lang/es', 0777, true);
        file_put_contents($this->root . '/lang/es/app.php', "<?php return ['hello' => 'Hola'];\n");

        [$code, $out] = temp_project::cli($this->root, ['lang:list']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('es', $out);

        [$code] = temp_project::cli($this->root, ['lang:build']);
        $this->assertSame(0, $code);
        $manifest = json_decode((string) file_get_contents($this->root . '/public/build/lang/manifest.json'), true);
        $this->assertArrayHasKey('es', $manifest);
        $this->assertFileExists($this->root . '/public/build/' . $manifest['es']['file']);
    }

    public function test_lang_publish_never_overwrites_without_force(): void
    {
        [$code, $out] = temp_project::cli($this->root, ['lang:publish', 'en']);
        $this->assertSame(0, $code, $out);
        $this->assertFileExists($this->root . '/lang/en/auth.php');

        $marker = $this->root . '/lang/en/auth.php';
        file_put_contents($marker, "<?php return ['failed' => 'CUSTOM'];\n");

        [$code, $out] = temp_project::cli($this->root, ['lang:publish', 'en']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('pulado', $out);
        $this->assertStringContainsString('CUSTOM', (string) file_get_contents($marker));

        [$code, $out] = temp_project::cli($this->root, ['lang:publish', 'en', '--force']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('atualizado', $out);
        $this->assertStringNotContainsString('CUSTOM', (string) file_get_contents($marker));
    }

    public function test_compiler_api_isolation_and_utf8(): void
    {
        $outDir = $this->root . '/public/build/lang-isolated';
        $prop = new \ReflectionProperty(\MUCRM\engine\core\kernel::class, 'base_path');
        $prop->setAccessible(true);
        $previous = $prop->getValue();
        $prop->setValue(null, str_replace('\\', '/', $this->root));

        try {
            translator::flush();
            $result = lang_compiler::build($outDir);
            $this->assertContains('pt_BR', $result['locales']);
            $this->assertNotEmpty($result['written']);

            $file = $outDir . '/' . $result['manifest']['pt_BR']['file'];
            $this->assertStringStartsWith('assets/lang/', $result['manifest']['pt_BR']['file']);
            $js = (string) file_get_contents($file);
            $this->assertStringContainsString('café ☕', $js);

            $again = lang_compiler::build($outDir);
            $this->assertContains('pt_BR', $again['skipped']);
            $this->assertSame([], $again['written']);
        } finally {
            $prop->setValue(null, $previous);
            translator::flush();
        }
    }

    public function test_perf_many_locales_and_keys_reports_real_times(): void
    {
        $sizes = [2, 5, 10, 20];
        $times = [];

        foreach ($sizes as $n) {
            $dir = sys_get_temp_dir() . '/mucrm_lang_perf_' . $n . '_' . bin2hex(random_bytes(3));
            mkdir($dir . '/lang', 0777, true);
            mkdir($dir . '/app', 0777, true);
            mkdir($dir . '/themes', 0777, true);

            for ($i = 0; $i < $n; $i++) {
                $locale = sprintf('L%02d', $i);
                mkdir($dir . '/lang/' . $locale, 0777, true);
                $lines = ["<?php\nreturn [\n"];

                for ($k = 0; $k < 1000; $k++) {
                    $lines[] = "  'k{$k}' => 'valor {$i}-{$k} com acento çãõ',\n";
                }

                $lines[] = "];\n";
                file_put_contents($dir . '/lang/' . $locale . '/bulk.php', implode('', $lines));
            }

            $prop = new \ReflectionProperty(\MUCRM\engine\core\kernel::class, 'base_path');
            $prop->setAccessible(true);
            $previous = $prop->getValue();
            $prop->setValue(null, str_replace('\\', '/', $dir));
            translator::flush();

            $outDir = $dir . '/out';
            $start = hrtime(true);

            try {
                $result = lang_compiler::build($outDir);
                $ms = (hrtime(true) - $start) / 1e6;
                $times[$n] = $ms;
                $custom = array_values(array_filter(
                    $result['locales'],
                    static fn (string $locale): bool => (bool) preg_match('/^L\d+$/', $locale)
                ));
                $this->assertCount($n, $custom, 'engine locales also appear in discovery');
                $this->assertGreaterThanOrEqual($n, count($result['written']));
            } finally {
                $prop->setValue(null, $previous);
                translator::flush();
                lang_compiler::clear($outDir);
                $this->remove_tree($dir);
            }
        }

        fwrite(STDERR, "\n[lang_compiler perf] locales→ms: " . json_encode($times) . "\n");
        $this->assertTrue($times[2] > 0);
        $this->assertTrue($times[20] >= $times[2] * 0.5);
    }

    private function remove_tree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
