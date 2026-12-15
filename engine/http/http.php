<?php

namespace MUCRM\engine\http;

/**
 * Fluent HTTP client for calls to external services (cURL in the engine).
 *
 *   $response = http::timeout(5)->retry(3)->get('https://api.example.com/status');
 *
 *   if ($response->successful()) {
 *       $data = $response->json();
 *   }
 */
class http
{
    /**
     * @param array<string, string> $headers
     */
    public static function with_headers(array $headers): pending_request
    {
        return (new pending_request())->with_headers($headers);
    }

    public static function with_token(string $token, string $type = 'Bearer'): pending_request
    {
        return (new pending_request())->with_token($token, $type);
    }

    public static function with_body(string $body, string $contentType = 'application/json'): pending_request
    {
        return (new pending_request())->with_body($body, $contentType);
    }

    public static function as_form(): pending_request
    {
        return (new pending_request())->as_form();
    }

    /**
     * Maximum request time, in seconds.
     */
    public static function timeout(int $seconds): pending_request
    {
        return (new pending_request())->timeout($seconds);
    }

    /**
     * Maximum time to open the connection, in seconds.
     */
    public static function connect_timeout(int $seconds): pending_request
    {
        return (new pending_request())->connect_timeout($seconds);
    }

    /**
     * Total attempts, and the base wait (ms) between them.
     */
    public static function retry(int $times, int $sleep_milliseconds = 100): pending_request
    {
        return (new pending_request())->retry($times, $sleep_milliseconds);
    }

    public static function get(string $url, array $query = []): response
    {
        return (new pending_request())->get($url, $query);
    }

    public static function post(string $url, array $data = []): response
    {
        return (new pending_request())->post($url, $data);
    }

    public static function put(string $url, array $data = []): response
    {
        return (new pending_request())->put($url, $data);
    }

    public static function delete(string $url, array $data = []): response
    {
        return (new pending_request())->delete($url, $data);
    }
}
