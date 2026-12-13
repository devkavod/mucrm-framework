<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\headers;
use MUCRM\engine\http\status;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\support\log;
use MUCRM\engine\support\request;

/**
 * Middleware webhook.signature:{nome}: a rota só aceita webhook assinado pelo remetente
 * configurado, dentro da janela de tempo, e roda cada evento uma vez só.
 *
 *   // config/system.php
 *   'webhooks' => [
 *       'incoming' => [
 *           'pagamentos' => ['secret' => env('WEBHOOK_PAGAMENTOS_SECRET', '')],
 *       ],
 *   ],
 *
 *   // routes/api.php
 *   uri::post('/webhooks/pagamentos', [pagamento_webhook_handler::class, 'store'])
 *       ->middleware('webhook.signature:pagamentos');
 *
 * Confere X-Signature (HMAC-SHA256 de "{X-Timestamp}.{corpo}", ver
 * http\webhook_signature) e recusa com 401 o que vier sem assinatura, com assinatura
 * errada ou com X-Timestamp fora da janela ('tolerance', padrão 300 s: o mesmo pedido
 * copiado e reenviado depois não passa).
 *
 * O mesmo evento (X-Webhook-Id; sem ele, a própria assinatura) não roda duas vezes: a
 * repetição recebe a resposta da primeira, com Idempotent-Replayed: true. Se a primeira
 * deu erro 5xx, a resposta não fica guardada e a nova tentativa do remetente processa.
 *
 * 'secret' aceita uma lista (o novo e o antigo) para trocar o segredo sem perder evento.
 */
class verify_webhook extends middleware
{
    protected string $alias = 'webhook.signature';

    /** Por quanto tempo (segundos) a chave do evento fica guardada. */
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

        // O remetente mandou Idempotency-Key: o middleware idempotency global já cuida.
        $idempotencyKey = self::server_header(\MUCRM\engine\http\idempotency::HEADER);

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return true;
        }

        // Um evento, uma execução. Sem id, a assinatura identifica o pedido (é única
        // por hora e corpo): o mesmo pedido copiado não roda de novo dentro da janela.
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
