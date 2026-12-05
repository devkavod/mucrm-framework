<?php

namespace MUCRM\Tests\queue;

use MUCRM\engine\eloquent\query\grammar;
use MUCRM\engine\eloquent\query\mysql_grammar;
use MUCRM\engine\eloquent\query\postgre_grammar;
use MUCRM\engine\eloquent\query\sql_server_grammar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * SQL de compile_queue_next_job() em cada gramática: parâmetros nomeados e filtro
 * opcional por fila.
 */
class queue_grammar_test extends TestCase
{
    /** @return array<string, array{class-string<grammar>}> */
    public static function grammars(): array
    {
        return [
            'mysql'  => [mysql_grammar::class],
            'pgsql'  => [postgre_grammar::class],
            'sqlsrv' => [sql_server_grammar::class],
        ];
    }

    /** @param class-string<grammar> $class */
    private function grammar(string $class): grammar
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    /** @param class-string<grammar> $class */
    #[DataProvider('grammars')]
    public function test_without_queue_filter(string $class): void
    {
        $sql = $this->grammar($class)->compile_queue_next_job();

        $this->assertStringContainsString(':expired', $sql);
        $this->assertStringContainsString(':now', $sql);
        $this->assertStringNotContainsString(':queue', $sql);
        $this->assertStringContainsString('mucrm_jobs', $sql);
    }

    /** @param class-string<grammar> $class */
    #[DataProvider('grammars')]
    public function test_with_queue_filter(string $class): void
    {
        $sql = $this->grammar($class)->compile_queue_next_job(true);

        $this->assertMatchesRegularExpression('/AND\s+queue\s*=\s*:queue/', $sql);
        $this->assertSame(1, substr_count($sql, ':queue'));
    }

    /** @param class-string<grammar> $class */
    #[DataProvider('grammars')]
    public function test_filter_does_not_change_the_rest_of_the_query(string $class): void
    {
        $grammar = $this->grammar($class);

        $withFilter = preg_replace('/AND\s+queue\s*=\s*:queue/', '', $grammar->compile_queue_next_job(true));

        $this->assertSame(
            preg_replace('/\s+/', ' ', $grammar->compile_queue_next_job()),
            preg_replace('/\s+/', ' ', $withFilter)
        );
    }

    public function test_mysql_uses_skip_locked_by_default(): void
    {
        $this->assertMatchesRegularExpression('/FOR UPDATE SKIP LOCKED\s*$/', (new mysql_grammar())->compile_queue_next_job());
    }

    public function test_mysql_without_skip_locked_uses_plain_for_update(): void
    {
        $sql = (new mysql_grammar(false))->compile_queue_next_job(true);

        $this->assertMatchesRegularExpression('/FOR UPDATE\s*$/', $sql);
        $this->assertStringNotContainsString('SKIP LOCKED', $sql);
        $this->assertStringContainsString(':queue', $sql);
    }

    /** @return array<string, array{string, bool}> */
    public static function server_versions(): array
    {
        return [
            'MySQL 8.0.36'               => ['8.0.36', true],
            'MySQL 8.0.0'                => ['8.0.0', false],
            'MySQL 5.7.44'               => ['5.7.44-log', false],
            'MariaDB 10.4 (XAMPP)'       => ['10.4.32-MariaDB', false],
            'MariaDB 10.4 prefixado'     => ['5.5.5-10.4.32-MariaDB', false],
            'MariaDB 10.6'               => ['10.6.16-MariaDB-0ubuntu0.22.04.1', true],
            'MariaDB 11 prefixado'       => ['5.5.5-11.4.2-MariaDB', true],
            'versão ilegível'            => ['', true],
        ];
    }

    #[DataProvider('server_versions')]
    public function test_supports_skip_locked(string $version, bool $expected): void
    {
        $this->assertSame($expected, mysql_grammar::supports_skip_locked($version));
    }
}
