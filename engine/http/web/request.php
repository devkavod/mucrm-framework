<?php

namespace MUCRM\engine\http\web;

/**
 * HTTP request (GET, POST, SERVER, and FILES). Its data does not change after it is created.
 *
 * Part of the small http\web group of classes (router, request, response, and dispatcher).
 * Application routing uses MUCRM\engine\router (the uri facade); request and response
 * from this group are what the module() helper uses when calling module handlers.
 */
final class request
{
    /**
     * @param array<string, mixed> $query  Query string ($_GET).
     * @param array<string, mixed> $body   Body ($_POST).
     * @param array<string, mixed> $server Server data ($_SERVER).
     * @param array<string, mixed> $files  Uploaded files ($_FILES).
     */
    public function __construct(
        private readonly array $query,
        private readonly array $body,
        private readonly array $server,
        private readonly array $files,
    ) {
    }

    /**
     * Builds the request from $_GET, $_POST, $_SERVER and $_FILES. The POST _method field replaces
     * the HTTP method (PUT, PATCH, DELETE on forms).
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

    /** HTTP method, uppercased. */
    public function method(): string
    {
        return strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET'));
    }

    /** Request path, without the query string and without the site folder ('/' at the root). */
    public function path(): string
    {
        return \MUCRM\engine\support\url_manager::request_path($this->server);
    }

    /** Value from POST or, if it is missing, from the query string. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }

    /** Whether the key arrived in POST or in the query string. */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->body) || array_key_exists($key, $this->query);
    }

    /** Whether the Accept header asks for application/json. */
    public function expects_json(): bool
    {
        $accept = (string) ($this->server['HTTP_ACCEPT'] ?? '');

        return str_contains($accept, 'application/json');
    }

    /** Checks the CSRF token from _token, X-CSRF-TOKEN, or X-XSRF-TOKEN. */
    public function validate_csrf(): bool
    {
        $token = (string) ($this->body['_token']
            ?? $this->server['HTTP_X_CSRF_TOKEN']
            ?? $this->server['HTTP_X_XSRF_TOKEN']
            ?? '');

        return \MUCRM\engine\support\session::validate_token($token);
    }
}
