<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\websocket\websocket;

/**
 * Replaces the WebSocket server in tests: records the messages and connects to nothing.
 *
 *   websocket_fake::fake();
 *   $user->notify(new invoice_paid_notification($invoice));
 *   websocket_fake::assert_sent_to($user);
 *
 *   websocket::send($user, 'order.updated', ['id' => 15]);
 *   websocket_fake::assert_sent_to($user, 'order.updated', fn (array $data) => $data['id'] === 15);
 *
 *   websocket_fake::clear();
 */
final class websocket_fake
{
    private static bool $active = false;

    /** @var list<array{to: list<string>, event: string, data: array<string, mixed>}> */
    private static array $sent = [];

    /** Starts recording the messages. */
    public static function fake(): void
    {
        self::$active = true;
        self::$sent   = [];
    }

    /** Is the fake on? */
    public static function active(): bool
    {
        return self::$active;
    }

    /** Forgets the messages and goes back to the real server. */
    public static function clear(): void
    {
        self::$active = false;
        self::$sent   = [];
    }

    /**
     * Records a message. Called by websocket while the fake is on.
     *
     * @param list<string>         $to
     * @param array<string, mixed> $data
     */
    public static function record(array $to, string $event, array $data): int
    {
        self::$sent[] = ['to' => $to, 'event' => $event, 'data' => $data];

        return count($to);
    }

    /** @return list<array{to: list<string>, event: string, data: array<string, mixed>}> */
    public static function sent(): array
    {
        return self::$sent;
    }

    /**
     * Did this person receive the event? With $callback, the data has to pass it too.
     *
     * @param (callable(array<string, mixed>): bool)|null $callback
     */
    public static function assert_sent_to(object $user, string $event = websocket::NOTIFICATION, ?callable $callback = null): void
    {
        $address = websocket::address($user);

        foreach (self::$sent as $message) {
            if ($message['event'] === $event && in_array($address, $message['to'], true) && ($callback === null || $callback($message['data']))) {
                return;
            }
        }

        throw new \RuntimeException("Nenhuma mensagem [{$event}] do WebSocket para {$address}.");
    }

    /** Fails if the number of messages is different. */
    public static function assert_sent_count(int $count): void
    {
        $actual = count(self::$sent);

        if ($actual !== $count) {
            throw new \RuntimeException("Esperava {$count} mensagem(ns) no WebSocket, gravou {$actual}.");
        }
    }

    /** Fails if any message was sent. */
    public static function assert_nothing_sent(): void
    {
        self::assert_sent_count(0);
    }
}
