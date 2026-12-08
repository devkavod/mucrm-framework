<?php

namespace MUCRM\engine\http\web;

/**
 * Requisição HTTP imutável (GET, POST, SERVER e FILES).
 *
 * Faz parte da pilha HTTP mínima de http\web (router, request, response e dispatcher).
 * O roteamento da aplicação usa MUCRM\engine\router (facade uri); request e response
 * desta pilha são usados pelo helper module() ao chamar handlers de módulos.
 */
final class request
{
    /**
     * @param array<string, mixed> $query  Query string ($_GET).
     * @param array<string, mixed> $body   Corpo ($_POST).
     * @param array<string, mixed> $server Dados do servidor ($_SERVER).
     * @param array<string, mixed> $files  Arquivos enviados ($_FILES).
     */
    public function __construct(
        private readonly array $query,
        private readonly array $body,
        private readonly array $server,
        private readonly array $files,
    ) {
    }

    /**
     * Cria a requisição a partir das superglobais. O campo _method do POST substitui
     * o método HTTP (PUT, PATCH, DELETE em formulários).
     */
    public static function capture(): self
    {
        $body = $_POST;

        if (isset($body['_method'])) {
            $_SERVER['REQUEST_METHOD'] = strtoupper((string) $body['_method']);
            unset($body['_method']);
        }

        return new self($_GET, $body, $_SERVER, $_FILES);
    }

    /** Método HTTP em maiúsculas. */
    public function method(): string
    {
        return strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET'));
    }

    /** Caminho da requisição, sem query string e sem a pasta do site ('/' na raiz). */
    public function path(): string
    {
        return \MUCRM\engine\support\url_manager::request_path($this->server);
    }

    /** Valor do POST ou, na falta dele, da query string. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }

    /** Indica se a chave veio no POST ou na query string. */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->body) || array_key_exists($key, $this->query);
    }

    /** Indica se o cabeçalho Accept pede application/json. */
    public function expects_json(): bool
    {
        $accept = (string) ($this->server['HTTP_ACCEPT'] ?? '');

        return str_contains($accept, 'application/json');
    }

    /** Confere o token CSRF de _token, X-CSRF-TOKEN ou X-XSRF-TOKEN. */
    public function validate_csrf(): bool
    {
        $token = (string) ($this->body['_token']
            ?? $this->server['HTTP_X_CSRF_TOKEN']
            ?? $this->server['HTTP_X_XSRF_TOKEN']
            ?? '');

        return \MUCRM\engine\support\session::validate_token($token);
    }
}
