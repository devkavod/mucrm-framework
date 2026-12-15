<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\idempotency as store;
use MUCRM\engine\http\status;

/**
 * HTTP idempotency via the Idempotency-Key header (writes: POST/PUT/PATCH/DELETE).
 * Already in the kernel. Without the key, the request goes straight through.
 *
 *   // on the route, if you drop the global one:
 *   uri::group(['middleware' => ['idempotency']], function () { ... });
 */
class idempotency extends middleware
{
    protected string $alias = 'idempotency';

    /** @var list<string> */
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if (!in_array($method, self::WRITE_METHODS, true)) {
            return true;
        }

        $key = self::incoming_key();

        if ($key === null || $key === '') {
            return true;
        }

        return self::guard($key);
    }

    /**
     * Runs the request once per key: the first one goes through (and the response is stored),
     * a repeat gets the same response without running again, one still in progress
     * gets 409, and the same key with a different body gets 422. Also used by
     * webhook.signature, with the event id.
     *
     * @param string $label              Key name in the messages (Idempotency-Key, X-Webhook-Id).
     * @param bool   $retryOnServerError A 5xx response is not stored: the next attempt runs again.
     */
    public static function guard(string $key, string $label = store::HEADER, bool $retryOnServerError = false): bool
    {
        $method      = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path        = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $body        = \MUCRM\engine\support\request::raw_body();
        $fingerprint = store::fingerprint($method, $path, $body);

        $existing = store::get($key);

        if (is_array($existing)) {
            if (($existing['fingerprint'] ?? null) !== $fingerprint) {
                if (!\MUCRM\engine\http\headers::sent()) {
                    status::send(422);
                    \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
                }

                echo json_encode([
                    'message' => "{$label} já usada com outro pedido.",
                ], JSON_UNESCAPED_UNICODE);

                return false;
            }

            if (($existing['status'] ?? '') === 'pending') {
                if (!\MUCRM\engine\http\headers::sent()) {
                    status::send(409);
                    \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
                }

                echo json_encode([
                    'message' => "Pedido com esta {$label} ainda em andamento.",
                ], JSON_UNESCAPED_UNICODE);

                return false;
            }

            if (($existing['status'] ?? '') === 'completed') {
                store::replay($existing);
            }
        }

        if (!store::begin($key, $fingerprint, 86400, $retryOnServerError)) {
            // Race: another request stored pending at this moment.
            $again = store::get($key);

            if (is_array($again) && ($again['status'] ?? '') === 'completed') {
                store::replay($again);
            }

            if (!\MUCRM\engine\http\headers::sent()) {
                status::send(409);
                \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
            }

            echo json_encode([
                'message' => "Pedido com esta {$label} ainda em andamento.",
            ], JSON_UNESCAPED_UNICODE);

            return false;
        }

        return true;
    }

    private static function incoming_key(): ?string
    {
        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];

        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, store::HEADER) === 0) {
                return trim((string) $value);
            }
        }

        $server = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;

        return is_string($server) ? trim($server) : null;
    }
}
