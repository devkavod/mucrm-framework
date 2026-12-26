<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\headers;
use MUCRM\engine\http\idempotency as event_store;
use MUCRM\engine\http\status;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\support\log;
use MUCRM\engine\support\request;

/**
 * Middleware webhook.signature:{name}: accepts only webhooks (calls another system makes to
 * yours) signed with the configured secret and sent a short time ago, and runs each event once.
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
 * The same event (X-Webhook-Id, or the same time and body) does not run twice:
 * the repeat gets the first response, with Idempotent-Replayed: true. If the first
 * returned 5xx, the response is not stored and the sender's next attempt is processed.
 *
 * 'secret' accepts a list with the new and the old secret, so you can change it without losing events.
 */
class verify_webhook extends middleware
{
    protected string $alias = 'webhook.signature';

    /** How long (seconds) the event key is kept. */
    private const EVENT_TTL = 86400;

    /** Checks the signature and the time, and makes sure the event runs only once. */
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

        // The same event runs once. The id says it is the same event on every attempt. If the sender did
        // not sign the id, someone who copied the request could change it, so the time and the body
        // (which are signed) always lead to the key of the first delivery.
        $signed  = 'webhook:' . $name . ':signed:' . hash('sha256', trim((string) $timestamp) . '.' . $body);
        $eventId = trim((string) self::server_header(webhook_signature::HEADER_ID));
        $key     = $eventId !== '' ? 'webhook:' . $name . ':id:' . $eventId : $signed;

        $seen = event_store::cache_key($signed . ':event');

        $id_is_signed = webhook_signature::id_is_signed(
            $eventId,
            $body,
            self::server_header(webhook_signature::HEADER_ID_SIGNATURE),
            $timestamp,
            $config['secret']
        );

        if (!event_store::store()->add_seconds($seen, $key, self::EVENT_TTL) && !$id_is_signed) {
            $key = (string) (event_store::store()->get($seen) ?? $key);
        }

        return idempotency::guard($key, webhook_signature::HEADER_ID, true);
    }

    /**
     * The settings of this sender in config/system.php.
     *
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
