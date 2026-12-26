<?php

namespace MUCRM\engine\http;

/**
 * Calls external services over HTTP (uses cURL).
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
     * Starts a request with these headers.
     *
     * @param array<string, string> $headers
     */
    public static function with_headers(array $headers): pending_request
    {
        return (new pending_request())->with_headers($headers);
    }

    /** Starts a request with the header "Authorization: Bearer {token}". */
    public static function with_token(string $token, string $type = 'Bearer'): pending_request
    {
        return (new pending_request())->with_token($token, $type);
    }

    /** Starts a request that sends this text exactly as it is. */
    public static function with_body(string $body, string $contentType = 'application/json'): pending_request
    {
        return (new pending_request())->with_body($body, $contentType);
    }

    /** Starts a request that sends the data as a form instead of JSON. */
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
     * How many attempts in total, and the base wait (in milliseconds) between them.
     */
    public static function retry(int $times, int $sleep_milliseconds = 100): pending_request
    {
        return (new pending_request())->retry($times, $sleep_milliseconds);
    }

    /** Sends a GET. $query goes to the URL (?key=value). */
    public static function get(string $url, array $query = []): response
    {
        return (new pending_request())->get($url, $query);
    }

    /** Sends a POST with $data as JSON. */
    public static function post(string $url, array $data = []): response
    {
        return (new pending_request())->post($url, $data);
    }

    /** Sends a PUT with $data as JSON. */
    public static function put(string $url, array $data = []): response
    {
        return (new pending_request())->put($url, $data);
    }

    /** Sends a PATCH with $data as JSON. */
    public static function patch(string $url, array $data = []): response
    {
        return (new pending_request())->patch($url, $data);
    }

    /** Sends a DELETE with $data as JSON. */
    public static function delete(string $url, array $data = []): response
    {
        return (new pending_request())->delete($url, $data);
    }

    /** Status and headers only, without the body. */
    public static function head(string $url, array $query = []): response
    {
        return (new pending_request())->head($url, $query);
    }
}
