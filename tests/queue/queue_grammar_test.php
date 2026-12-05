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
}
