<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\cache_clear_command;

/**
 * cache:clear remove *.cache também em subpastas de namespace.
 */
class cache_clear_test extends console_case
{
    public function test_clears_nested_namespace_cache_files(): void
    {
        $this->put('storage/framework/cache/top.cache', 'x');
        $this->put('storage/framework/cache/scheduler/nested.cache', 'y');
        $this->put('storage/cache/views/v.php', '<?php');

        [$code, $output] = $this->run_command(cache_clear_command::class, 'cache:clear');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Cache cleared.', $output);
        $this->assertFileDoesNotExist(base_path('storage/framework/cache/top.cache'));
        $this->assertFileDoesNotExist(base_path('storage/framework/cache/scheduler/nested.cache'));
        $this->assertFileDoesNotExist(base_path('storage/cache/views/v.php'));
        $this->assertDirectoryExists(base_path('storage/framework/cache'));
    }

    public function test_unknown_option_deletes_nothing(): void
    {
        $this->put('storage/framework/cache/top.cache', 'x');

        foreach (['--al', 'views'] as $wrong) {
            [$code, $output] = $this->run_command(cache_clear_command::class, 'cache:clear', $wrong);

            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString('unknown option: ' . $wrong, $output);
        }

        $this->assertFileExists(base_path('storage/framework/cache/top.cache'));
    }

    public function test_keeps_what_cannot_be_rebuilt_while_it_is_valid(): void
    {
        $valid   = json_encode(['expires' => time() + 600, 'content' => 1]);
        $expired = json_encode(['expires' => time() - 600, 'content' => 1]);

        foreach (['queue_batch', 'scheduler', 'idempotency', 'metrics'] as $namespace) {
            $this->put("storage/framework/cache/{$namespace}/valid.cache", $valid);
            $this->put("storage/framework/cache/{$namespace}/expired.cache", $expired);
        }

        $this->put('storage/framework/cache/reports/valid.cache', $valid);

        // Uma flag ligada no painel não vence nunca.
        $flag = new \MUCRM\engine\support\flag(new \MUCRM\engine\cache\file_cache('flags'));
        $flag->activate('checkout_v2');

        [$code, $output] = $this->run_command(cache_clear_command::class, 'cache:clear');
        $this->assertTrue($flag->active('checkout_v2'));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Kept: 5 file(s)', $output);
        $this->assertFileDoesNotExist(base_path('storage/framework/cache/reports/valid.cache'));

        foreach (['queue_batch', 'scheduler', 'idempotency', 'metrics'] as $namespace) {
            $this->assertFileExists(base_path("storage/framework/cache/{$namespace}/valid.cache"));
            $this->assertFileDoesNotExist(base_path("storage/framework/cache/{$namespace}/expired.cache"));
        }

        [, $output] = $this->run_command(cache_clear_command::class, 'cache:clear', '--all');

        $this->assertStringNotContainsString('Kept', $output);
        $this->assertDirectoryDoesNotExist(base_path('storage/framework/cache/queue_batch'));
    }
}
