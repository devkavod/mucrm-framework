<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\inertia\response;
use PHPUnit\Framework\Assert;

/**
 * Checks for Inertia pages in the app's tests (PHPUnit).
 *
 *   use MUCRM\engine\testing\inertia_assertions;
 *
 *   class customer_handler_test extends TestCase
 *   {
 *       use inertia_assertions;
 *
 *       public function test_show(): void
 *       {
 *           $page = $this->assert_inertia((new customer_handler())->show('acme'), 'customers/Show', [
 *               'customer.name' => 'Acme',
 *               'related'     => fn (array $related) => count($related) === 3,
 *           ]);
 *
 *           $this->assert_inertia_missing($page, 'customer.password');
 *       }
 *   }
 *
 * The props are checked as the browser receives them: closures already ran, and models and to()
 * are already JSON. A key with dots goes inside the arrays (customer.name).
 */
trait inertia_assertions
{
    /**
     * Inertia page the way the browser receives it.
     *
     * @param array<string, string> $headers Simulates a visit: ['X-Inertia-Partial-Data' => 'logs', ...].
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
     * Checks the component and the props (an expected value, or a closure that returns true).
     *
     * @param array<string, mixed> $props 'customer.name' => 'Acme' or 'customers' => fn ($v) => count($v) === 3
     * @return array<string, mixed> The page, for other asserts without building it again.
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

    /** The props exist (accepts the page returned by assert_inertia). */
    protected function assert_inertia_has(response|array $page, string ...$keys): void
    {
        $page = $page instanceof response ? $this->inertia_page($page) : $page;

        foreach ($keys as $key) {
            Assert::assertTrue(self::inertia_prop_exists($page['props'], $key), "A prop [{$key}] não existe na página [{$page['component']}].");
        }
    }

    /** The props are absent: useful to make sure sensitive data does not go to the browser. */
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
