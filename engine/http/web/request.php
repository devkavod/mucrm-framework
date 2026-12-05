<?php

namespace MUCRM\engine\http\web;

final class request
{
    /** @param array<string, mixed> $query */
    /** @param array<string, mixed> $body */
    public function __construct(
        private readonly array $query,
        private readonly array $body,
        private readonly array $server,
        private readonly array $files,
    ) {
    }

    public static function capture(): self
    {
        $body = $_POST;

        if (isset($body['_method'])) {
            $_SERVER['REQUEST_METHOD'] = strtoupper((string) $body['_method']);
            unset($body['_method']);
        }

        return new self($_GET, $body, $_SERVER, $_FILES);
    }

    public function method(): string
    {
        return strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET'));
    }

    public function path(): string
    {
        if (isset($this->query['route'])) {
            $route = '/' . trim((string) $this->query['route'], '/');

            return $route === '/' ? '/' : $route;
        }

        $uri = (string) parse_url((string) ($this->server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $uri = '/' . trim($uri, '/');

        // Remove prefix do script quando servido via public/index.php
        $script = (string) ($this->server['SCRIPT_NAME'] ?? '');
        $base   = rtrim(str_replace('\\', '/', dirname($script)), '/');

        if ($base !== '' && $base !== '/' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base));
            $uri = $uri === '' ? '/' : $uri;
        }

        $uri = '/' . trim((string) $uri, '/');

        return $uri === '/' ? '/' : $uri;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->body) || array_key_exists($key, $this->query);
    }

    public function expects_json(): bool
    {
        $accept = (string) ($this->server['HTTP_ACCEPT'] ?? '');

        return str_contains($accept, 'application/json');
    }

    public function validate_csrf(): bool
    {
        $token = (string) ($this->body['_token']
            ?? $this->server['HTTP_X_CSRF_TOKEN']
            ?? $this->server['HTTP_X_XSRF_TOKEN']
            ?? '');

        return \MUCRM\engine\support\session::validate_token($token);
    }
}
