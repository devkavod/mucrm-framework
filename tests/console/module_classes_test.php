<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{make_data_command, make_job_command, make_middleware_command, make_model_command};
use MUCRM\engine\http\middleware\middleware_registry;
use MUCRM\engine\queue\scheduler;

/**
 * --module= em make:model, make:job, make:data e make:middleware, e a descoberta de
 * middlewares e jobs agendados dentro dos módulos.
 */
class module_classes_test extends console_case
{
    public function test_classes_go_to_the_module(): void
    {
        $cases = [
            [make_model_command::class, 'make:model', 'post', 'app/modules/mc_blog/models/post.php', 'MUCRM\\modules\\mc_blog\\models'],
            [make_job_command::class, 'make:job', 'publish_posts', 'app/modules/mc_blog/jobs/publish_posts_job.php', 'MUCRM\\modules\\mc_blog\\jobs'],
            [make_data_command::class, 'make:data', 'post', 'app/modules/mc_blog/data/post_data.php', 'MUCRM\\modules\\mc_blog\\data'],
            [make_middleware_command::class, 'make:middleware', 'ensure_author', 'app/modules/mc_blog/middlewares/ensure_author.php', 'MUCRM\\modules\\mc_blog\\middlewares'],
        ];

        foreach ($cases as [$command, $name, $arg, $file, $namespace]) {
            [$code, $output] = $this->run_command($command, $name, $arg, '--module=mc_blog');

            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString("namespace {$namespace};", $this->read($file), $file);

            exec('php -l ' . escapeshellarg(base_path($file)), $lint, $status);
            $this->assertSame(0, $status, $file);
        }

        $this->assertStringContainsString(
            '\\MUCRM\\modules\\mc_blog\\middlewares\\ensure_author::class',
            $this->read('app/modules/mc_blog/middlewares/ensure_author.php')
        );
    }

    public function test_without_module_nothing_changes(): void
    {
        $this->assertSame(0, $this->run_command(make_job_command::class, 'make:job', 'mc_report')[0]);
        $this->assertStringContainsString('namespace MUCRM\\shared\\jobs;', $this->read('app/shared/jobs/mc_report_job.php'));

        $this->assertSame(0, $this->run_command(make_data_command::class, 'make:data', 'mc_user')[0]);
        $this->assertStringContainsString('namespace MUCRM\\http\\data;', $this->read('app/http/data/mc_user_data.php'));
    }

    public function test_model_rejects_module_and_path_together(): void
    {
        [$code, $output] = $this->run_command(make_model_command::class, 'make:model', 'modules/x', 'entry', '--module=y');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('não os dois', $output);
    }

    public function test_module_middleware_alias_is_discovered(): void
    {
        $this->put('app/modules/mc_forum/middlewares/mc_moderator.php', <<<'PHP'
<?php

namespace MUCRM\modules\mc_forum\middlewares;

use MUCRM\engine\http\middleware\middleware;

class mc_moderator extends middleware
{
    protected string $alias = 'forum:moderator';

    public function handle(): bool
    {
        return true;
    }
}
PHP);
        require_once base_path('app/modules/mc_forum/middlewares/mc_moderator.php');

        middleware_registry::discover();

        $this->assertSame('MUCRM\\modules\\mc_forum\\middlewares\\mc_moderator', middleware_registry::resolve('forum:moderator'));
    }

    public function test_module_jobs_are_scheduled(): void
    {
        $this->put('app/modules/mc_rank/jobs/mc_refresh_job.php', <<<'PHP'
<?php

namespace MUCRM\modules\mc_rank\jobs;

use MUCRM\engine\queue\job;

class mc_refresh_job extends job
{
    public function schedule(): ?string
    {
        return '@daily';
    }

    public function handle(): void
    {
    }
}
PHP);
        require_once base_path('app/modules/mc_rank/jobs/mc_refresh_job.php');

        $jobs = (new \ReflectionMethod(scheduler::class, 'discover_jobs'))->invoke(new scheduler());

        $this->assertContains('MUCRM\\modules\\mc_rank\\jobs\\mc_refresh_job', $jobs);
    }
}
