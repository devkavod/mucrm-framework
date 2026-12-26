<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\http\http;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\support\crypt;
use RuntimeException;

/**
 * Calls a URL of another system with the notification data. An answer that is not 2xx is a
 * failure: it appears in notifier::failures() and, on the queue, is tried again after a wait
 * that grows each time.
 *
 *   public function to_webhook(object $notifiable): array
 *   {
 *       return [
 *           'url'     => $notifiable->webhook_url,
 *           'payload' => ['evento' => 'fatura.paga', 'fatura' => $this->invoice->id],
 *           'secret'  => $notifiable->webhook_secret,   // signs it (X-Signature)
 *       ];
 *   }
 *
 * With a secret (in the message, or in webhook_secret() of who receives), each attempt carries
 * X-Webhook-Id (always the same), X-Timestamp and X-Signature, which prove who sent it (see
 * http\webhook_signature). On the queue, the secret is encrypted with APP_KEY.
 *
 * On the queue: 'tries' (attempts) and 'backoff' (seconds between them) in the message, or
 * system.webhooks.tries and system.webhooks.backoff. Default: 5 attempts, waiting 30 s, 2 min,
 * 10 min and 1 h.
 */
final class webhook_channel implements queueable_channel
{
    public const TRIES = 5;

    /** @var list<int> */
    public const BACKOFF = [30, 120, 600, 3600];

    /** Calls the URL now. */
    public function send(object $notifiable, notification $notification): void
    {
        $this->deliver(self::prepare($notifiable, $notification));
    }

    /** Prepares the call and puts it on the queue. */
    public function queue(object $notifiable, notification $notification): void
    {
        send_notification_job::push_for('webhook', self::prepare($notifiable, $notification), $notification);
    }

    /** Makes the call. Throws when the answer is not 2xx. */
    public function deliver(array $prepared): void
    {
        $url     = (string) ($prepared['url'] ?? '');
        $method  = strtoupper((string) ($prepared['method'] ?? 'POST'));
        $payload = is_array($prepared['payload'] ?? null) ? $prepared['payload'] : [];
        $headers = is_array($prepared['headers'] ?? null) ? $prepared['headers'] : [];

        if ($url === '') {
            throw new RuntimeException('Webhook sem URL.');
        }

        // GET puts the data on the URL; the others put JSON in the body. That text is what gets signed.
        $body = $method === 'GET' ? '' : (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers['User-Agent'] ??= 'MUCRM-Webhook';

        if (is_string($prepared['id'] ?? null) && $prepared['id'] !== '') {
            $headers[webhook_signature::HEADER_ID] = $prepared['id'];
        }

        $secret = self::secret($prepared);

        if ($secret !== null) {
            // The time of this attempt: even hours later, the receiver still accepts it.
            $headers = array_merge($headers, webhook_signature::headers($body, $secret, null, $headers[webhook_signature::HEADER_ID] ?? null));
        }

        // The URL usually comes from the customer. A webhook between the company's own servers
        // needs system.webhooks.allow_internal.
        $request = http::with_headers($headers)
            ->timeout(max(1, (int) self::config('timeout', 10)))
            ->public_only(!(bool) self::config('allow_internal', false));

        $response = match ($method) {
            'GET'    => $request->get($url, $payload),
            'PUT'    => $request->with_body($body)->put($url),
            'DELETE' => $request->with_body($body)->delete($url),
            default  => $request->with_body($body)->post($url),
        };

        if (!$response->successful()) {
            throw new RuntimeException("Webhook {$url} respondeu HTTP {$response->status()}.");
        }
    }

    /**
     * Everything needed for the call: URL, body, headers, event id, encrypted secret and attempts.
     *
     * @return array<string, mixed>
     */
    private static function prepare(object $notifiable, notification $notification): array
    {
        $message = $notification->to_webhook($notifiable);

        if ($message === null) {
            // No to_webhook(): use the URL of who receives, and to_array() as the body.
            $url = self::url($notifiable);

            if ($url === '') {
                throw new RuntimeException('Notificação sem to_webhook() nem URL no notifiable.');
            }

            $message = ['url' => $url, 'payload' => $notification->to_array($notifiable), 'method' => 'POST'];
        }

        $secret = $message['secret'] ?? (method_exists($notifiable, 'webhook_secret') ? $notifiable->webhook_secret() : null);

        $prepared = [
            'url'     => (string) ($message['url'] ?? ''),
            'method'  => strtoupper((string) ($message['method'] ?? 'POST')),
            'payload' => is_array($message['payload'] ?? null) ? $message['payload'] : [],
            'headers' => self::string_headers($message['headers'] ?? []),
            'id'      => is_string($message['id'] ?? null) && $message['id'] !== '' ? $message['id'] : webhook_signature::new_id(),
            'tries'   => max(1, (int) ($message['tries'] ?? self::config('tries', self::TRIES))),
            'backoff' => array_values(array_map('intval', (array) ($message['backoff'] ?? self::config('backoff', self::BACKOFF)))),
        ];

        if (is_string($secret) && $secret !== '') {
            // Encrypted, so nobody reads the secret by looking at the queue (database or Redis).
            $prepared['secret'] = crypt::encrypt_string($secret);
        }

        return $prepared;
    }

    /** The decrypted secret, or null (unsigned webhook). */
    private static function secret(array $prepared): ?string
    {
        $encrypted = $prepared['secret'] ?? null;

        if (!is_string($encrypted) || $encrypted === '') {
            return null;
        }

        return crypt::decrypt_string($encrypted);
    }

    /**
     * @return array<string, string>
     */
    private static function string_headers(mixed $headers): array
    {
        $clean = [];

        foreach (is_array($headers) ? $headers : [] as $name => $value) {
            if (is_string($name) && $name !== '' && is_scalar($value)) {
                $clean[$name] = (string) $value;
            }
        }

        return $clean;
    }

    private static function config(string $key, mixed $default): mixed
    {
        $value = function_exists('config') ? config('system.webhooks.' . $key) : null;

        return $value ?? $default;
    }

    private static function url(object $notifiable): string
    {
        if (method_exists($notifiable, 'route_notification_for_webhook')) {
            $routed = $notifiable->route_notification_for_webhook();

            if (is_string($routed) && $routed !== '') {
                return $routed;
            }
        }

        return '';
    }
}
