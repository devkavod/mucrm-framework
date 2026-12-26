<?php

namespace MUCRM\engine\websocket;

use MUCRM\engine\http\http;
use MUCRM\engine\http\trusted_proxy;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\support\app_key;
use MUCRM\engine\support\log;
use MUCRM\engine\testing\websocket_fake;

/**
 * Sends messages to whoever has the site open, with no page reload.
 *
 *   $user->notify(new invoice_paid_notification($invoice));        // via(): ['database', 'websocket']
 *
 *   websocket::send($user, 'order.updated', ['id' => $order->id]); // any event, with no notification
 *
 * On the page: onNotification() and onMessage() from @mucrm/websocket, or js_websocket() in
 * a .mucrm.php view.
 *
 * The message goes to every tab and device of that person. If none is open, the message is lost:
 * use the database channel to keep it. Needs php mucrm websocket:serve running.
 *
 * config/system.php:
 *   'websocket' => [
 *       'enabled' => env('WEBSOCKET_ENABLED', false),
 *       'host'    => env('WEBSOCKET_HOST', '127.0.0.1'),   // where the server listens
 *       'port'    => env('WEBSOCKET_PORT', 8090),
 *       'url'     => env('WEBSOCKET_URL', ''),             // address for the browser; empty = guessed
 *       'allowed_origins' => [],                           // sites that may connect; empty = any
 *   ],
 */
final class websocket
{
    /** Name of the protocol: the browser sends [PROTOCOL, token] when it connects. */
    public const PROTOCOL = 'mucrm';

    /** Event used by the notification channel. */
    public const NOTIFICATION = 'notification';

    /** Maximum size of the data in a message, in bytes: it is for notices, not for files. */
    public const MAX_DATA = 65536;

    /** Is the WebSocket on in the config? */
    public static function enabled(): bool
    {
        return (bool) config('system.websocket.enabled', false);
    }

    /**
     * Sends an event to a person (or a list of them).
     *
     * @param object|iterable<object> $to    The logged-in model, as in auth('user').
     * @param string                  $event Name the page listens to ('order.updated').
     * @param array<string, mixed>    $data
     * @return int How many tabs and devices received it.
     *
     * @throws \RuntimeException WebSocket off, or the server did not answer.
     */
    public static function send(object|iterable $to, string $event, array $data = []): int
    {
        return self::deliver(self::addresses($to), $event, $data);
    }

    /**
     * Same as send(), but receives addresses instead of models (the queue stores addresses).
     *
     * @internal
     *
     * @param list<string>         $addresses
     * @param array<string, mixed> $data
     */
    public static function deliver(array $addresses, string $event, array $data): int
    {
        if (trim($event) === '') {
            throw new \InvalidArgumentException('Evento do WebSocket sem nome.');
        }

        // (object): an empty array reaches the page as {} and not as [].
        $message = json_encode(
            ['event' => $event, 'data' => $data === [] ? (object) [] : $data],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        );

        if (strlen($message) > self::MAX_DATA) {
            throw new \InvalidArgumentException("Mensagem do WebSocket grande demais no evento [{$event}]: envie só o id e busque o resto na página.");
        }

        if (websocket_fake::active()) {
            return websocket_fake::record($addresses, $event, $data);
        }

        $delivered = 0;

        // 1000 addresses at a time, so a long list still fits in one request.
        foreach (array_chunk($addresses, 1000) as $group) {
            $delivered += self::publish(['action' => 'send', 'to' => $group, 'message' => $message]);
        }

        return $delivered;
    }

    /**
     * Closes the connections of the person, and each tab has to ask to connect again. Called on
     * logout and when the password changes: whoever is still logged in is back in seconds. An error
     * only goes to the log, because the logout itself already worked.
     */
    public static function refresh(object $user): void
    {
        if (!self::enabled() || websocket_fake::active()) {
            return;
        }

        try {
            self::publish(['action' => 'refresh', 'to' => [self::address($user)]]);
        } catch (\Throwable $e) {
            log::warning('WebSocket: as conexões abertas não foram renovadas: ' . $e->getMessage());
        }
    }

    /**
     * What a browser needs to connect: the address and a token for these people (the same
     * browser may be logged in on more than one guard).
     *
     * @param list<object> $users
     * @param int          $seconds How long the connection may last before asking again.
     * @return array{url: string, token: string}
     */
    public static function credentials(array $users, int $seconds): array
    {
        return [
            'url'   => self::public_url(),
            'token' => token::issue(self::addresses($users), time() + max(1, $seconds)),
        ];
    }

    /**
     * The address of a person: "users:15" (table and id). It is the same for the login and for the
     * notification, even when they use different model classes.
     */
    public static function address(object $user): string
    {
        if (method_exists($user, 'route_notification_for_websocket')) {
            $address = (string) $user->route_notification_for_websocket();
        } else {
            $model   = method_exists($user, 'get_table') && method_exists($user, 'get_primary_key');
            $name    = $model ? $user->get_table() : get_class($user);
            $id      = (string) ($user->{$model ? $user->get_primary_key() : 'id'} ?? '');
            $address = $id === '' ? '' : "{$name}:{$id}";
        }

        if ($address === '') {
            throw new \RuntimeException('WebSocket: ' . get_class($user) . ' sem id.');
        }

        return $address;
    }

    /** Is the server up? Its numbers, or an exception. Used by GET /up. */
    public static function status(): array
    {
        $response = http::timeout(2)->connect_timeout(1)->get(self::server_url() . '/health');
        $status   = json_decode($response->body(), true);

        if (!$response->successful() || !is_array($status)) {
            throw new \RuntimeException("HTTP {$response->status()}");
        }

        return $status;
    }

    /**
     * Secrets that sign what the app sends to the server: one for each APP_KEY accepted.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function publish_secrets(): array
    {
        return array_map(static fn (string $key): string => hash_hmac('sha256', 'websocket.publish', $key), app_key::all());
    }

    /**
     * Address the browser connects to. Without WEBSOCKET_URL: on a development machine, the port of
     * the server itself; in production, /ws on the site's address, which Nginx or Apache passes on to
     * the server.
     */
    private static function public_url(): string
    {
        $configured = trim((string) config('system.websocket.url', ''));

        if ($configured !== '') {
            return $configured;
        }

        $host = trusted_proxy::host();

        if (config('system.environment') === 'local') {
            $name = preg_replace('/:\d+$/', '', $host);

            return "ws://{$name}:" . self::port() . '/ws';
        }

        return (trusted_proxy::is_secure() ? 'wss' : 'ws') . "://{$host}/ws";
    }

    private static function port(): int
    {
        return (int) config('system.websocket.port', 8090);
    }

    /** Address the app uses to talk to the server, on this machine or on the internal network. */
    private static function server_url(): string
    {
        return 'http://' . server::reachable((string) config('system.websocket.host', '127.0.0.1')) . ':' . self::port();
    }

    /**
     * Sends a signed request to the server.
     *
     * @param array<string, mixed> $request
     * @return int Connections reached.
     */
    private static function publish(array $request): int
    {
        if (!self::enabled()) {
            throw new \RuntimeException('WebSocket desligado: ponha WEBSOCKET_ENABLED=true no .env.');
        }

        app_key::require_current('O WebSocket');

        $body = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $url  = self::server_url();

        try {
            $response = http::with_headers(webhook_signature::headers($body, self::publish_secrets()[0]))
                ->with_body($body)
                ->connect_timeout(1)
                ->timeout(3)
                ->post($url . '/publish');
        } catch (\Throwable $e) {
            throw new \RuntimeException("O servidor WebSocket não respondeu em {$url}. Ele está rodando (php mucrm websocket:serve)? {$e->getMessage()}", 0, $e);
        }

        if (!$response->successful()) {
            throw new \RuntimeException("O servidor WebSocket recusou a mensagem: HTTP {$response->status()} {$response->body()}");
        }

        return (int) (json_decode($response->body(), true)['delivered'] ?? 0);
    }

    /**
     * @param object|iterable<object> $to
     * @return list<string>
     */
    private static function addresses(object|iterable $to): array
    {
        // Some models can be used in a foreach; even so, it is only one person.
        $people    = is_array($to) || ($to instanceof \Traversable && !method_exists($to, 'get_primary_key')) ? $to : [$to];
        $addresses = [];

        foreach ($people as $person) {
            $addresses[] = self::address($person);
        }

        return array_values(array_unique($addresses));
    }
}
