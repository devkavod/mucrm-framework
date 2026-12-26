<?php

namespace MUCRM\engine\http\web;

/**
 * HTTP response. html(), json(), and redirect() send the response and stop the script.
 *
 * Part of the small http\web group of classes (router, request, response, and dispatcher).
 * Application routing uses MUCRM\engine\router (the uri facade); request and response
 * from this group are what the module() helper uses when calling module handlers.
 */
final class response
{
    private int $status = 200;

    /** @var array<string, string> */
    private array $headers = [];

    /** Sets the HTTP status. */
    public function status(int $code): self
    {
        $this->status = $code;

        return $this;
    }

    /** Sets a response header. */
    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    /** Sends HTML and stops the script. */
    public function html(string $content, ?int $status = null): never
    {
        $this->send($content, 'text/html; charset=UTF-8', $status ?? $this->status);
    }

    /**
     * Sends JSON (accents kept as they are) and stops the script.
     *
     * @param array<string, mixed> $data   Response data.
     * @param int                  $status HTTP status.
     */
    public function json(array $data, int $status = 200): never
    {
        $this->send(json_encode($data, JSON_UNESCAPED_UNICODE), 'application/json; charset=UTF-8', $status);
    }

    /** Redirects and stops the script. */
    public function redirect(string $url, int $status = 302): never
    {
        $this->header('Location', $url);
        $this->send('', 'text/html; charset=UTF-8', $status);
    }

    private function send(string $body, string $contentType, int $status): never
    {
        if (!\MUCRM\engine\http\headers::sent()) {
            \MUCRM\engine\http\status::send($status);
            \MUCRM\engine\http\headers::set('Content-Type: ' . $contentType);

            foreach ($this->headers as $name => $value) {
                \MUCRM\engine\http\headers::set($name . ': ' . $value);
            }
        }

        echo $body;

        \MUCRM\engine\core\kernel::terminate();
    }
}
