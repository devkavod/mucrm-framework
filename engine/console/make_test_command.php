<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * make:test — cria um teste (PHPUnit).
 *
 *   php mucrm make:test customer_import          → tests/feature/customer_import_test.php
 *   php mucrm make:test cnpj_format --unit       → tests/unit/cnpj_format_test.php
 *
 * O nome recebe o sufixo _test (o phpunit.xml do projeto procura *_test.php).
 */
final class make_test_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            $class = scaffolding::ensure_suffix(scaffolding::snake($positionals[0]), 'test');
            scaffolding::assert_identifier($class, 'Nome do teste');

            $kind = !empty($flags['unit']) ? 'unit' : 'feature';
            $path = kernel::base_path("tests/{$kind}/{$class}.php");

            scaffolding::write_file($path, $this->stub($kind, $class));

            $out->line('Teste criado: ' . scaffolding::relative($path));

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function stub(string $kind, string $class): string
    {
        $subject = str_replace('_', ' ', (string) preg_replace('/_test$/', '', $class));

        if ($kind === 'feature') {
            return self::feature_stub($class, $subject);
        }

        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace MUCRM\\tests\\{$kind};

use PHPUnit\\Framework\\TestCase;

/**
 * Teste: {$subject}.
 */
class {$class} extends TestCase
{
    public function test_example(): void
    {
        \$this->assertTrue(true);
    }
}

PHP;
    }

    /** Teste de feature: chama as rotas pelo kernel (testing\test_case). */
    private static function feature_stub(string $class, string $subject): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace MUCRM\\tests\\feature;

use MUCRM\\engine\\testing\\test_case;

/**
 * Teste: {$subject}.
 *
 * Com banco: use MUCRM\\engine\\testing\\refresh_database; dentro da classe. O banco é o do
 * .env.testing e cada teste roda numa transação desfeita no fim.
 */
class {$class} extends test_case
{
    public function test_home_page_opens(): void
    {
        \$this->get('/')->assert_ok();
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:test customer_import');
        $out->error('  php mucrm make:test cnpj_format --unit');
    }
}
