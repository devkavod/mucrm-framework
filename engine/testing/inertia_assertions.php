<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\inertia\response;
use PHPUnit\Framework\Assert;

/**
 * Asserts de páginas Inertia para os testes do app (PHPUnit).
 *
 *   use MUCRM\engine\testing\inertia_assertions;
 *
 *   class server_handler_test extends TestCase
 *   {
 *       use inertia_assertions;
 *
 *       public function test_show(): void
 *       {
 *           $page = $this->assert_inertia((new server_handler())->show('flame'), 'servers/Show', [
 *               'server.name' => 'Flame',
 *               'related'     => fn (array $related) => count($related) === 3,
 *           ]);
 *
 *           $this->assert_inertia_missing($page, 'server.password');
 *       }
 *   }
 *
 * As props são conferidas como o navegador as recebe: closures executadas, models e
 * to() já em JSON. Chaves com ponto entram em arrays (server.name).
 */
trait inertia_assertions
{
    /**
     * Página Inertia como o navegador recebe.
     *
     * @param array<string, string> $headers Simula uma visita: ['X-Inertia-Partial-Data' => 'logs', ...].
     * @return array<string, mixed>
     */
    protected function inertia_page(response $response, array $headers = []): array
    {
        $server = $_SERVER;

        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return json_decode(json_encode($response->to_page($server), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Confere o componente e as props (valor esperado ou closure que devolve true).
     *
     * @param array<string, mixed> $props 'server.name' => 'Flame' ou 'servers' => fn ($v) => count($v) === 3
     * @return array<string, mixed> A página, para outros asserts sem montá-la de novo.
     */
    protected function assert_inertia(mixed $response, string $component, array $props = []): array
    {
        Assert::assertInstanceOf(
            response::class,
            $response,
            'O handler não devolveu uma página Inertia: use return inertia(...).'
        );

        $page = $this->inertia_page($response);

        Assert::assertSame($component, $page['component'], "A página renderizada não é [{$component}].");

        foreach ($props as $key => $expected) {
            Assert::assertTrue(self::inertia_prop_exists($page['props'], (string) $key), "A prop [{$key}] não existe na página [{$component}].");

            $actual = self::inertia_prop($page['props'], (string) $key);

            if ($expected instanceof \Closure) {
                Assert::assertTrue((bool) $expected($actual), "A prop [{$key}] não passou na checagem.");
            } else {
                Assert::assertEquals($expected, $actual, "A prop [{$key}] tem outro valor.");
            }
        }

        return $page;
    }

    /** As props existem (aceita a página devolvida por assert_inertia). */
    protected function assert_inertia_has(response|array $page, string ...$keys): void
    {
        $page = $page instanceof response ? $this->inertia_page($page) : $page;

        foreach ($keys as $key) {
            Assert::assertTrue(self::inertia_prop_exists($page['props'], $key), "A prop [{$key}] não existe na página [{$page['component']}].");
        }
    }

    /** As props não existem: bom para garantir que um dado sensível não vai para o navegador. */
    protected function assert_inertia_missing(response|array $page, string ...$keys): void
    {
        $page = $page instanceof response ? $this->inertia_page($page) : $page;

        foreach ($keys as $key) {
            Assert::assertFalse(self::inertia_prop_exists($page['props'], $key), "A prop [{$key}] não deveria ir para a página [{$page['component']}].");
        }
    }

    /** @param array<string, mixed> $props */
    private static function inertia_prop_exists(array $props, string $key): bool
    {
        foreach (explode('.', $key) as $segment) {
            if (!is_array($props) || !array_key_exists($segment, $props)) {
                return false;
            }

            $props = $props[$segment];
        }

        return true;
    }

    /** @param array<string, mixed> $props */
    private static function inertia_prop(array $props, string $key): mixed
    {
        foreach (explode('.', $key) as $segment) {
            $props = $props[$segment];
        }

        return $props;
    }
}
