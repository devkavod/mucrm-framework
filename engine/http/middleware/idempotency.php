<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\idempotency as store;
use MUCRM\engine\http\status;

/**
 * Idempotência HTTP via cabeçalho Idempotency-Key (escrita: POST/PUT/PATCH/DELETE).
 * Já entra no kernel. Sem a chave, passa direto.
 *
 *   // na rota, se tirar o global:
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

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $body = (string) file_get_contents('php://input');
        $fingerprint = store::fingerprint($method, $path, $body);

        $existing = store::get($key);

        if (is_array($existing)) {
            if (($existing['fingerprint'] ?? null) !== $fingerprint) {
                if (!headers_sent()) {
                    status::send(422);
                    header('Content-Type: application/json; charset=UTF-8');
                }

                echo json_encode([
                    'message' => 'Idempotency-Key já usada com outro pedido.',
                ], JSON_UNESCAPED_UNICODE);

                return false;
            }

            if (($existing['status'] ?? '') === 'pending') {
                if (!headers_sent()) {
                    status::send(409);
                    header('Content-Type: application/json; charset=UTF-8');
                }

                echo json_encode([
                    'message' => 'Pedido com esta Idempotency-Key ainda em andamento.',
                ], JSON_UNESCAPED_UNICODE);

                return false;
            }

            if (($existing['status'] ?? '') === 'completed') {
                store::replay($existing);
            }
        }

        if (!store::begin($key, $fingerprint)) {
            // Corrida: outra requisição gravou pending neste instante.
            $again = store::get($key);

            if (is_array($again) && ($again['status'] ?? '') === 'completed') {
                store::replay($again);
            }

            if (!headers_sent()) {
                status::send(409);
                header('Content-Type: application/json; charset=UTF-8');
            }

            echo json_encode([
                'message' => 'Pedido com esta Idempotency-Key ainda em andamento.',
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
