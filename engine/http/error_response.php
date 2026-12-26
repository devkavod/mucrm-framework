<?php

namespace MUCRM\engine\http;

use MUCRM\engine\eloquent\model_not_found_exception;
use MUCRM\engine\support\translator;
use MUCRM\engine\template\view;

/**
 * Error response in the format the client asked for: the site's error page for a
 * browser, {"message": "..."} for an API, fetch, or anyone who accepts JSON.
 *
 * It only sends the status, the Content-Type, and the body. Clearing the output buffers
 * before and ending the request after is up to the caller.
 */
final class error_response
{
    /**
     * @param int                  $code HTTP status.
     * @param array<string, mixed> $data Data for the error page (message, file, line, trace).
     */
    public static function send(int $code, array $data = []): void
    {
        status::send($code);

        if (!headers::sent()) {
            // The handler may have set another type before the error.
            headers::set('Content-Type: ' . (self::wants_json() ? 'application/json; charset=utf-8' : 'text/html; charset=UTF-8'));
        }

        echo self::wants_json()
            ? json_encode(['message' => self::message($code, $data)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            : view::render_error($code, $data);
    }

    /** Response for an error nobody caught: 404 for a record that does not exist, 500 for the rest. */
    public static function send_exception(\Throwable $e): void
    {
        if ($e instanceof model_not_found_exception) {
            self::send(404, ['error' => 404]);

            return;
        }

        self::send(500, [
            'message' => $e->getMessage(),
            'file'    => $e->getFile(),
            'line'    => $e->getLine(),
            'trace'   => $e->getTraceAsString(),
        ]);
    }

    private static function wants_json(): bool
    {
        try {
            return request()->expects_json();
        } catch (\Throwable) {
            // The error happened before the request could be read.
            return false;
        }
    }

    /**
     * The real error message only goes out with system.debug on.
     *
     * @param array<string, mixed> $data
     */
    private static function message(int $code, array $data): string
    {
        if (isset($data['message']) && config('system.debug') === true) {
            return (string) $data['message'];
        }

        try {
            return translator::has("errors.{$code}.title") ? translator::get("errors.{$code}.title") : status::text($code);
        } catch (\Throwable) {
            return status::text($code);
        }
    }
}
