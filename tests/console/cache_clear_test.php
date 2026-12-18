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
}
