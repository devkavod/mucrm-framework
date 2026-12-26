<?php

namespace MUCRM\engine\http;

use Exception;
use MUCRM\engine\support\request_context;
use MUCRM\engine\testing\http_fake;

/**
 * One HTTP request being prepared: set the options, then call get(), post()... It is sent with
 * cURL (or answered by http_fake in tests).
 *
 *   http::timeout(5)->retry(3, 200)->get('https://api.example.com/status');
 */
class pending_request
{
    /** @var array<string, string> */
    protected array $headers = [];

    protected string $bodyFormat = 'json';

    /** Ready-made body (with_body): sent exactly as given, not encoded again. */
    protected ?string $rawBody = null;

    /** Maximum request time, in seconds (CURLOPT_TIMEOUT). */
    protected int $timeout = 30;

    /** Maximum time to open the connection, in seconds. */
    protected int $connect_timeout = 10;

    /** How many attempts in total (1 = no retry). */
    protected int $tries = 1;

    /** Refuses addresses of this server and of its internal network (public_only). */
    protected bool $public_only = false;

    /** Base wait between attempts, in milliseconds (the 2nd wait is twice this, the 3rd is three times...). */
    protected int $retry_delay_ms = 100;

    /**
     * @param array<string, string> $headers
     */
    public function with_headers(array $headers): self
    {
        $this->headers = array_merge($this->headers, $headers);

        return $this;
    }

    /** Sends the header "Authorization: Bearer {token}". */
    public function with_token(string $token, string $type = 'Bearer'): self
    {
        return $this->with_headers(['Authorization' => trim($type . ' ' . $token)]);
    }

    /** Sends the data as a form instead of JSON. */
    public function as_form(): self
    {
        $this->bodyFormat = 'form';

        return $this;
    }

    /**
     * Sends this body exactly as it is (e.g. the JSON that was signed). Data
     * passed to post()/put() is ignored.
     *
     *   http::with_body($json)->post($url);
     */
    public function with_body(string $body, string $contentType = 'application/json'): self
    {
        foreach (array_keys($this->headers) as $name) {
            if (strcasecmp((string) $name, 'Content-Type') === 0) {
                unset($this->headers[$name]);
            }
        }

        $this->rawBody = $body;
        $this->headers['Content-Type'] = $contentType;

        return $this;
    }

    /**
     * Maximum time for the whole request, in seconds.
     */
    public function timeout(int $seconds): self
    {
        $this->timeout = max(1, $seconds);

        return $this;
    }

    /**
     * Maximum time to open the connection, in seconds.
     */
    public function connect_timeout(int $seconds): self
    {
        $this->connect_timeout = max(1, $seconds);

        return $this;
    }

    /**
     * Accepts only addresses on the public internet. Use it whenever a customer typed the URL:
     * without it, they could make this server call services of your internal network.
     *
     * @throws \InvalidArgumentException On the call, when the URL points to an internal address.
     */
    public function public_only(bool $enabled = true): self
    {
        $this->public_only = $enabled;

        return $this;
    }

    /**
     * How many attempts in total, and the base wait (ms) between them.
     * The wait grows: the base before the 2nd attempt, twice the base before the 3rd, and so on.
     * Retries on a cURL error and on status 408, 429, 500, 502, 503, and 504.
     */
    public function retry(int $times, int $sleep_milliseconds = 100): self
    {
        $this->tries           = max(1, $times);
        $this->retry_delay_ms  = max(0, $sleep_milliseconds);

        return $this;
    }

    /** Sends a GET. $query is added to the URL (?key=value). */
    public function get(string $url, array $query = []): response
    {
        if ($query !== []) {
            $separator = str_contains($url, '?') ? '&' : '?';
            $url .= $separator . http_build_query($query);
        }

        return $this->send('GET', $url);
    }

    /** Sends a POST with $data in the body. */
    public function post(string $url, array $data = []): response
    {
        return $this->send('POST', $url, $data);
    }

    /** Sends a PUT with $data in the body. */
    public function put(string $url, array $data = []): response
    {
        return $this->send('PUT', $url, $data);
    }

    /** Sends a PATCH with $data in the body. */
    public function patch(string $url, array $data = []): response
    {
        return $this->send('PATCH', $url, $data);
    }

    /** Sends a DELETE with $data in the body. */
    public function delete(string $url, array $data = []): response
    {
        return $this->send('DELETE', $url, $data);
    }

    /** Status and headers only, without the body (does the file exist? how big is it?). */
    public function head(string $url, array $query = []): response
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        return $this->send('HEAD', $url);
    }

    /**
     * Sends the request, trying again when it is worth it.
     *
     * @throws Exception On a cURL error, when there are no attempts left.
     */
    protected function send(string $method, string $url, array $data = []): response
    {
        $method   = strtoupper($method);
        $attempt  = 0;
        $last_error = null;

        while ($attempt < $this->tries) {
            $attempt++;

            try {
                $response = $this->perform($method, $url, $data);

                if ($attempt < $this->tries && $this->is_transient_status($response->status())) {
                    $this->wait_before_retry($attempt);
                    continue;
                }

                return $response;
            } catch (\JsonException $e) {
                // The data cannot become JSON: trying again gives the same error.
                throw $e;
            } catch (\InvalidArgumentException $e) {
                // Address refused by public_only(): it stays refused.
                throw $e;
            } catch (Exception $e) {
                $last_error = $e;

                if ($attempt >= $this->tries) {
                    throw $e;
                }

                $this->wait_before_retry($attempt);
            }
        }

        throw $last_error ?? new Exception('MUCRM Http Error: falha sem resposta.');
    }

    /**
     * Makes one attempt.
     *
     * @throws Exception
     */
    protected function perform(string $method, string $url, array $data = []): response
    {
        $headers = $this->headers;
        $body    = null;

        if ($this->rawBody !== null) {
            $body = $this->rawBody;
            $headers['Content-Length'] = (string) strlen($body);

            // The fake records the data as an array, so tests can check it: turn the JSON back into one.
            $decoded = json_decode($body, true);
            $data    = is_array($decoded) ? $decoded : [];
        } elseif ($data !== []) {
            $is_json = $this->bodyFormat === 'json';
            $body    = $is_json ? json_encode($data, JSON_THROW_ON_ERROR) : http_build_query($data);

            // Keep the Content-Type the caller chose (application/vnd.api+json, for example).
            if (!self::has_header($headers, 'Content-Type')) {
                $headers['Content-Type'] = $is_json ? 'application/json' : 'application/x-www-form-urlencoded';
            }

            if ($is_json) {
                $headers['Content-Length'] = (string) strlen($body);
            }
        }

        $request_id = request_context::id();

        if ($request_id !== null && !self::has_header($headers, request_context::HEADER)) {
            $headers[request_context::HEADER] = $request_id;
        }

        $traceparent = \MUCRM\engine\telemetry\tracer::traceparent();

        if ($traceparent !== null && !self::has_header($headers, \MUCRM\engine\telemetry\tracer::HEADER_TRACEPARENT)) {
            $headers[\MUCRM\engine\telemetry\tracer::HEADER_TRACEPARENT] = $traceparent;
        }

        return \MUCRM\engine\telemetry\tracer::measure(
            'http.client',
            function () use ($method, $url, $data, $headers, $body) {
                if (http_fake::active()) {
                    return http_fake::intercept($method, $url, $data, $headers, $body);
                }

                return $this->perform_curl($method, $url, $headers, $body);
            },
            [
                'http.method' => $method,
                'http.url'    => \MUCRM\engine\telemetry\tracer::without_query($url),
            ]
        );
    }

    /**
     * @param array<string, string> $headers
     * @throws Exception
     */
    private function perform_curl(string $method, string $url, array $headers, ?string $body): response
    {
        $target = $this->public_only ? public_address::resolve($url) : null;
        $ch     = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);

        if ($target !== null) {
            // Connect to the addresses already checked. Looking the name up again could give another address.
            curl_setopt($ch, CURLOPT_RESOLVE, ["{$target['host']}:{$target['port']}:" . implode(',', $target['addresses'])]);
        }

        // Only http and https: with file:// or gopher://, a URL typed by a customer could read files here.
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        // On HEAD there is no body to wait for.
        curl_setopt($ch, CURLOPT_NOBODY, $method === 'HEAD');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->connect_timeout);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        if ($headers !== []) {
            $formatted = [];

            foreach ($headers as $key => $value) {
                $formatted[] = "{$key}: {$value}";
            }

            curl_setopt($ch, CURLOPT_HTTPHEADER, $formatted);
        }

        $raw        = curl_exec($ch);
        $error      = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);


        if ($error !== '') {
            throw new Exception('MUCRM Http Error: ' . $error);
        }

        $responseHeaders = is_string($raw) ? substr($raw, 0, $headerSize) : '';
        $responseBody    = is_string($raw) ? substr($raw, $headerSize) : '';

        return new response($responseBody, $statusCode, $responseHeaders);
    }

    /** Is this a temporary error, worth another attempt? */
    protected function is_transient_status(int $status): bool
    {
        return in_array($status, [408, 429, 500, 502, 503, 504], true);
    }

    /** Waits before the next attempt. */
    protected function wait_before_retry(int $attempt): void
    {
        if ($this->retry_delay_ms <= 0) {
            return;
        }

        // Attempt 1 waits the base, attempt 2 waits twice the base, and so on.
        usleep($this->retry_delay_ms * $attempt * 1000);
    }

    /**
     * @param array<string, string> $headers
     */
    protected static function has_header(array $headers, string $name): bool
    {
        foreach ($headers as $key => $_) {
            if (strcasecmp((string) $key, $name) === 0) {
                return true;
            }
        }

        return false;
    }
}
