<?php

namespace MUCRM\engine\http;

/**
 * Response of a call made with http::get(), http::post()...
 */
class response
{
    /** Raw body of the HTTP response. */
    protected string $body;

    /** HTTP status code returned (e.g. 200, 404, 500). */
    protected int $status;

    /** Raw headers of the HTTP response. */
    protected string $headers;

    /**
     * @param string $body Raw body returned.
     * @param int $status HTTP status code.
     * @param string $headers Response headers.
     */
    public function __construct(string $body, int $status, string $headers)
    {
        $this->body    = $body;
        $this->status  = $status;
        $this->headers = $headers;
    }

    /**
     * The body exactly as the server returned it.
     *
     * @return string
     */
    public function body(): string
    {
        return $this->body;
    }

    /**
     * The JSON body as an array. When the body is not valid JSON, returns an empty array.
     *
     * @param string|null $key Returns only this key (dots do not go into nested arrays).
     * @return mixed The full associative array, or just the requested key.
     */
    public function json(?string $key = null)
    {
        $decoded = json_decode($this->body, true) ?? [];

        if ($key !== null) {
            return $decoded[$key] ?? null;
        }

        return $decoded;
    }

    /**
     * HTTP status code of the response (e.g. 200, 401, 500).
     *
     * @return int
     */
    public function status(): int
    {
        return $this->status;
    }

    /**
     * Whether the response succeeded (status in the 200s).
     *
     * @return bool True when the status is between 200 and 299.
     */
    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Whether the response is an error (status 400 or above).
     *
     * @return bool True when the status is 400 or higher.
     */
    public function failed(): bool
    {
        return $this->status >= 400;
    }
}
