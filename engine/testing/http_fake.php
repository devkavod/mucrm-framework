<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\http\response;

/**
 * Stand-in for the HTTP client. Intercepts get/post/put/delete on pending_request
 * and records what was asked, without opening a socket.
 *
 *   http_fake::fake([
 *       'https://api.exemplo.com/status' => ['body' => '{"ok":true}', 'status' => 200],
 *   ]);
 *
 *   http_fake::fake(fn (string $method, string $url) => new response('{}', 200, ''));
 *
 *   http_fake::assert_sent(fn (string $method, string $url) => $method === 'GET');
 *   http_fake::clear();
 */
final class http_fake
{
    private static bool $active = false;

    /** @var mixed */
    private static $stub = null;

    /** @var list<array{method: string, url: string, data: array, headers: array<string, string>}> */
    private static array $recorded = [];

    /** @var array<string, int> */
    private static array $sequence_index = [];

    /**
     * Turns the fake on. Array of URL => response, or callable(method, url, data, headers).
     * A response is a response, an array {body, status, headers?} or a list of those (a queue).
     *
     * @param array<string, mixed>|callable $stub
     */
    public static function fake(array|callable $stub = []): void
    {
        self::$active         = true;
        self::$stub           = $stub;
        self::$recorded       = [];
        self::$sequence_index = [];
    }

    public static function active(): bool
    {
        return self::$active;
    }

    public static function clear(): void
    {
        self::$active         = false;
        self::$stub           = null;
        self::$recorded       = [];
        self::$sequence_index = [];
    }

    /**
     * @param array<string, string> $headers
     */
    public static function intercept(string $method, string $url, array $data, array $headers, ?string $body = null): response
    {
        self::$recorded[] = [
            'method'  => strtoupper($method),
            'url'     => $url,
            'data'    => $data,
            'headers' => $headers,
            // The body as it would go out on cURL (JSON, a form, or with_body()).
            'body'    => $body,
        ];

        if (is_callable(self::$stub) && !is_array(self::$stub)) {
            $result = (self::$stub)(strtoupper($method), $url, $data, $headers);

            return self::to_response($result);
        }

        $map = is_array(self::$stub) ? self::$stub : [];

        foreach ($map as $pattern => $definition) {
            if (!self::url_matches((string) $pattern, $url, strtoupper($method))) {
                continue;
            }

            if (is_array($definition) && self::is_list($definition) && $definition !== [] && !self::is_response_array($definition)) {
                $key = (string) $pattern;
                $i   = self::$sequence_index[$key] ?? 0;
                $item = $definition[$i] ?? $definition[array_key_last($definition)];
                self::$sequence_index[$key] = $i + 1;

                return self::to_response($item);
            }

            return self::to_response($definition);
        }

        if (isset($map['*'])) {
            return self::to_response($map['*']);
        }

        return new response('', 200, '');
    }

    /**
     * @return list<array{method: string, url: string, data: array, headers: array<string, string>}>
     */
    public static function recorded(): array
    {
        return self::$recorded;
    }

    /**
     * @param callable(string, string, array, array<string, string>): bool $callback
     */
    public static function assert_sent(callable $callback): void
    {
        foreach (self::$recorded as $entry) {
            if ($callback($entry['method'], $entry['url'], $entry['data'], $entry['headers'])) {
                return;
            }
        }

        throw new \RuntimeException('Nenhuma requisição HTTP gravada bate com a asserção.');
    }

    public static function assert_sent_count(int $count): void
    {
        $actual = count(self::$recorded);

        if ($actual !== $count) {
            throw new \RuntimeException("Esperava {$count} requisição(ões) HTTP, gravou {$actual}.");
        }
    }

    public static function assert_nothing_sent(): void
    {
        self::assert_sent_count(0);
    }

    /**
     * Shortcut for building the stub response.
     *
     * @param array<string, mixed>|string $body
     */
    public static function response(array|string $body = '', int $status = 200, string $headers = ''): response
    {
        if (is_array($body)) {
            $body = (string) json_encode($body);
        }

        return new response($body, $status, $headers);
    }

    private static function to_response(mixed $definition): response
    {
        if ($definition instanceof response) {
            return $definition;
        }

        if (is_array($definition) && self::is_response_array($definition)) {
            $body = $definition['body'] ?? '';

            if (is_array($body)) {
                $body = (string) json_encode($body);
            }

            return new response((string) $body, (int) ($definition['status'] ?? 200), (string) ($definition['headers'] ?? ''));
        }

        if (is_string($definition)) {
            return new response($definition, 200, '');
        }

        return new response('', 200, '');
    }

    private static function url_matches(string $pattern, string $url, string $method): bool
    {
        if ($pattern === '*') {
            return true;
        }

        // "GET https://..." or just the URL
        if (preg_match('/^(GET|POST|PUT|PATCH|DELETE)\s+(.+)$/i', $pattern, $m)) {
            if (strtoupper($m[1]) !== $method) {
                return false;
            }
            $pattern = $m[2];
        }

        if (str_ends_with($pattern, '*')) {
            return str_starts_with($url, substr($pattern, 0, -1));
        }

        return $pattern === $url;
    }

    /** @param array<mixed> $value */
    private static function is_list(array $value): bool
    {
        if ($value === []) {
            return true;
        }

        return array_keys($value) === range(0, count($value) - 1);
    }

    /** @param array<mixed> $value */
    private static function is_response_array(array $value): bool
    {
        return array_key_exists('body', $value) || array_key_exists('status', $value);
    }
}
