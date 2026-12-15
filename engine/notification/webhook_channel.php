<?php

namespace MUCRM\engine\notification;

use MUCRM\engine\http\http;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\support\crypt;
use RuntimeException;

/**
 * Delivers over HTTP (pending_request / http_fake). A response outside 2xx counts
 * as failure: it shows up in notifier::failures() and, on the queue, the worker
 * retries with a growing delay.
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
 * With a secret (on the message, or webhook_secret() on the notifiable), every
 * attempt carries X-Webhook-Id (the same one each time), X-Timestamp and
 * X-Signature (see http\webhook_signature). On the queue, the secret is encrypted
 * with APP_KEY inside the payload.
 *
 * Queue attempts: 'tries' and 'backoff' on the message, or system.webhooks.tries
 * and system.webhooks.backoff; default is 5 tries with waits of 30s, 2 min, 10 min and 1 h.
 */
final class webhook_channel implements queueable_channel
{
    public const TRIES = 5;

    /** @var list<int> */
    public const BACKOFF = [30, 120, 600, 3600];

    public function send(object $notifiable, notification $notification): void
    {
        $this->deliver(self::prepare($notifiable, $notification));
    }

    public function queue(object $notifiable, notification $notification): void
    {
        send_notification_job::push_for('webhook', self::prepare($notifiable, $notification), $notification);
    }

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
            // Time of this attempt: a retry hours later still falls inside the window.
            $headers = array_merge($headers, webhook_signature::headers($body, $secret));
        }

        $request = http::with_headers($headers)->timeout(max(1, (int) self::config('timeout', 10)));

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
     * Target, body, headers, event id, secret (encrypted) and attempts, as data.
     *
     * @return array<string, mixed>
     */
    private static function prepare(object $notifiable, notification $notification): array
    {
        $message = $notification->to_webhook($notifiable);

        if ($message === null) {
            // No to_webhook(): the notifiable's URL, and to_array() as the body.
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
            // In the queue payload (database or Redis) the secret is not readable.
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
