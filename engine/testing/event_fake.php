<?php

namespace MUCRM\engine\testing;

/**
 * Records event::dispatch() and does not run the event class or the listeners.
 *
 *   event_fake::fake();
 *   $this->post('/invoices/15/pay');
 *   event_fake::assert_dispatched('invoice_paid', fn (customer $customer) => $customer->id === 7);
 *
 *   event_fake::clear();
 *
 * A name that no event or listener has is recorded as well: a test without the fake shows
 * whether the alias is right.
 */
final class event_fake
{
    private static bool $active = false;

    /** @var list<array{event: string, data: array<int|string, mixed>}> */
    private static array $dispatched = [];

    /** Starts recording the events. */
    public static function fake(): void
    {
        self::$active     = true;
        self::$dispatched = [];
    }

    /** Is the fake on? */
    public static function active(): bool
    {
        return self::$active;
    }

    /** Forgets what was recorded and goes back to running the events. */
    public static function clear(): void
    {
        self::$active     = false;
        self::$dispatched = [];
    }

    /** @param array<int|string, mixed> $data Used by event::dispatch() while the fake is on. */
    public static function record(string $event, array $data): void
    {
        self::$dispatched[] = ['event' => $event, 'data' => $data];
    }

    /** @return list<array{event: string, data: array<int|string, mixed>}> */
    public static function dispatched(): array
    {
        return self::$dispatched;
    }

    /**
     * Was the event dispatched? With $callback, some dispatch has to pass it too; it gets
     * the same data as handle().
     *
     * @param (callable(mixed...): bool)|null $callback
     */
    public static function assert_dispatched(string $event, ?callable $callback = null): void
    {
        foreach (self::$dispatched as $dispatch) {
            if ($dispatch['event'] === $event && ($callback === null || $callback(...$dispatch['data']))) {
                return;
            }
        }

        throw new \RuntimeException("O evento [{$event}] não foi disparado" . ($callback !== null ? ' com os dados esperados.' : '.'));
    }

    /** Fails if the event was dispatched. */
    public static function assert_not_dispatched(string $event): void
    {
        self::assert_dispatched_count($event, 0);
    }

    /** Fails if the event was not dispatched exactly this many times. */
    public static function assert_dispatched_count(string $event, int $count): void
    {
        $actual = count(array_keys(array_column(self::$dispatched, 'event'), $event, true));

        if ($actual !== $count) {
            throw new \RuntimeException("Esperava {$count} disparo(s) do evento [{$event}], houve {$actual}.");
        }
    }
}
