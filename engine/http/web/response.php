<?php

namespace MUCRM\engine\http\web;

final class response
{
    private int $status = 200;

    /** @var array<string, string> */
    private array $headers = [];

    public function status(int $code): self
    {
        $this->status = $code;

        return $this;
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function html(string $content, ?int $status = null): never
    {
        $this->send($content, 'text/html; charset=UTF-8', $status ?? $this->status);
    }

    /** @param array<string, mixed> $data */
    public function json(array $data, int $status = 200): never
    {
        $this->send(json_encode($data, JSON_UNESCAPED_UNICODE), 'application/json; charset=UTF-8', $status);
    }

    public function redirect(string $url, int $status = 302): never
    {
        $this->header('Location', $url);
        $this->send('', 'text/html; charset=UTF-8', $status);
    }

    private function send(string $body, string $contentType, int $status): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: ' . $contentType);

            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        echo $body;

        exit;
    }
}
