<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\headers;
use MUCRM\engine\http\status;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\support\log;
use MUCRM\engine\support\request;

/**
 * Middleware webhook.signature:{name}: the route accepts only a webhook signed by the
 * configured sender, inside the time window, and runs each event once.
 *
 *   // config/system.php
 *   'webhooks' => [
 *       'incoming' => [
 *           'payments' => ['secret' => env('WEBHOOK_PAYMENTS_SECRET', '')],
 *       ],
 *   ],
 *
 *   // routes/api.php
 *   uri::post('/webhooks/payments', [payment_webhook_handler::class, 'store'])
 *       ->middleware('webhook.signature:payments');
 *
 * Checks X-Signature (HMAC-SHA256 of "{X-Timestamp}.{body}", see
 * http\webhook_signature) and rejects with 401 anything missing a signature, with a
 * bad signature, or with X-Timestamp outside the window ('tolerance', default 300s:
 * the same request copied and resent later does not pass).
 *
 * The same event (X-Webhook-Id; without it, the signature itself) does not run twice:
 * the repeat gets the first response, with Idempotent-Replayed: true. If the first
 * returned 5xx, the response is not stored and the sender's next attempt is processed.
 *
 * 'secret' accepts a list (the new one and the old) so the secret can rotate without dropping an event.
 */
class verify_webhook extends middleware
{
    protected string $alias = 'webhook.signature';

    /** How long (seconds) the event key is kept. */
    private const EVENT_TTL = 86400;

    public function handle(string $name = ''): bool
    {
        $config = self::config_for($name);

        $body      = request::raw_body();
        $signature = self::server_header(webhook_signature::HEADER_SIGNATURE);
        $timestamp = self::server_header(webhook_signature::HEADER_TIMESTAMP);

        $reason = webhook_signature::check(
            $body,
            $signature,
            $timestamp,
            $config['secret'],
            (int) ($config['tolerance'] ?? webhook_signature::TOLERANCE)
        );

        if ($reason !== null) {
            log::warning("Webhook [{$name}] recusado: {$reason}.", ['ip' => request::current()->ip()]);

            self::reject(401, match ($reason) {
                webhook_signature::MISSING => 'Webhook sem assinatura (X-Signature e X-Timestamp).',
                webhook_signature::EXPIRED => 'Webhook fora da janela de tempo: X-Timestamp antigo ou adiantado.',
                default                    => 'Assinatura do webhook inválida.',
            });

            return false;
        }

        // The sender sent Idempotency-Key: the global idempotency middleware already handles it.
        $idempotencyKey = self::server_header(\MUCRM\engine\http\idempotency::HEADER);

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return true;
        }

        // One event, one run. Without an id, the signature identifies the request (it is
        // unique per time and body): the same copied request does not run again inside the window.
        $eventId = self::server_header(webhook_signature::HEADER_ID);
        $key     = 'webhook:' . $name . ':' . ($eventId !== null && $eventId !== '' ? $eventId : hash('sha256', (string) $signature));

        return idempotency::guard($key, webhook_signature::HEADER_ID, true);
    }

    /**
     * @return array{secret: string|list<string>, tolerance?: int}
     */
    public static function config_for(string $name): array
    {
        $name = trim($name);

        if ($name === '') {
            throw new \InvalidArgumentException("Use o middleware com o nome do remetente: 'webhook.signature:pagamentos'.");
        }

        $config = config('system.webhooks.incoming.' . $name);
        $secret = is_array($config) ? ($config['secret'] ?? null) : null;
        $valid  = is_string($secret) ? $secret !== '' : (is_array($secret) && array_filter($secret, static fn ($s): bool => is_string($s) && $s !== '') !== []);

        if (!$valid) {
            throw new \RuntimeException("Webhook [{$name}] sem segredo: configure system.webhooks.incoming.{$name}.secret (no .env).");
        }

        return $config;
    }

    private static function server_header(string $name): ?string
    {
        $key   = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $_SERVER[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private static function reject(int $code, string $message): void
    {
        if (!headers::sent()) {
            status::send($code);
            headers::set('Content-Type: application/json; charset=UTF-8');
        }

        echo json_encode(['message' => $message], JSON_UNESCAPED_UNICODE);
    }
}
