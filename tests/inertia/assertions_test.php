<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\testing\inertia_assertions;
use PHPUnit\Framework\AssertionFailedError;

class assertions_test extends inertia_case
{
    use inertia_assertions;

    private function page(): \MUCRM\engine\inertia\response
    {
        return inertia('servers/Show', [
            'server'  => ['name' => 'Flame', 'stats' => ['online' => 120], 'password' => null],
            'related' => fn () => [1, 2, 3],
            'logs'    => inertia()->optional(fn () => ['x']),
            'model'   => new class () implements \JsonSerializable {
                public function jsonSerialize(): array
                {
                    return ['id' => 7];
                }
            },
        ]);
    }

    public function test_component_and_props(): void
    {
        $page = $this->assert_inertia($this->page(), 'servers/Show', [
            'server.name'         => 'Flame',
            'server.stats.online' => 120,
            'server.password'     => null,
            'related'             => fn (array $related) => count($related) === 3,
            'model.id'            => 7,
        ]);

        $this->assert_inertia_has($page, 'server.stats', 'errors', 'auth.user', 'app.name');
        $this->assert_inertia_missing($page, 'logs', 'server.email');
        $this->assertSame('/', $page['url']);
    }

    public function test_partial_reload(): void
    {
        $page = $this->inertia_page($this->page(), [
            'X-Inertia'                   => 'true',
            'X-Inertia-Partial-Component' => 'servers/Show',
            'X-Inertia-Partial-Data'      => 'logs',
        ]);

        $this->assertSame(['logs' => ['x']], array_diff_key($page['props'], ['errors' => 1]));
    }

    public function test_wrong_component_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('A página renderizada não é [servers/Index].');

        $this->assert_inertia($this->page(), 'servers/Index');
    }

    public function test_wrong_value_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('A prop [server.name] tem outro valor.');

        $this->assert_inertia($this->page(), 'servers/Show', ['server.name' => 'Outro']);
    }

    public function test_missing_prop_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('A prop [server.email] não existe');

        $this->assert_inertia($this->page(), 'servers/Show', ['server.email' => 'a@b.c']);
    }

    public function test_closure_and_missing_fail(): void
    {
        try {
            $this->assert_inertia($this->page(), 'servers/Show', ['related' => fn () => false]);
            $this->fail('A closure falsa deveria falhar.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('A prop [related] não passou na checagem.', $e->getMessage());
        }

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('A prop [server.name] não deveria ir');

        $this->assert_inertia_missing($this->page(), 'server.name');
    }

    public function test_not_an_inertia_response_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('use return inertia(...)');

        $this->assert_inertia('<html>', 'Home');
    }
}
