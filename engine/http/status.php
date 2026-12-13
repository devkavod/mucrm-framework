<?php

namespace MUCRM\engine\http;

/**
 * Envia o status HTTP com a descrição na linha de status.
 *
 * http_response_code() sozinho manda só o número, e o Apache (mod_php) troca os
 * códigos que ele não conhece por 500 — o 419 do CSRF chegava ao navegador como 500.
 * Com a linha completa ("HTTP/1.1 419 Page Expired") o código chega como foi definido.
 *
 *   status::send(419);
 */
final class status
{
    /** @var array<int, string> */
    public const TEXTS = [
        100 => 'Continue',
        101 => 'Switching Protocols',
        102 => 'Processing',
        103 => 'Early Hints',
        200 => 'OK',
        201 => 'Created',
        202 => 'Accepted',
        203 => 'Non-Authoritative Information',
        204 => 'No Content',
        205 => 'Reset Content',
        206 => 'Partial Content',
        207 => 'Multi-Status',
        208 => 'Already Reported',
        226 => 'IM Used',
        300 => 'Multiple Choices',
        301 => 'Moved Permanently',
        302 => 'Found',
        303 => 'See Other',
        304 => 'Not Modified',
        305 => 'Use Proxy',
        307 => 'Temporary Redirect',
        308 => 'Permanent Redirect',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        402 => 'Payment Required',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        406 => 'Not Acceptable',
        407 => 'Proxy Authentication Required',
        408 => 'Request Timeout',
        409 => 'Conflict',
        410 => 'Gone',
        411 => 'Length Required',
        412 => 'Precondition Failed',
        413 => 'Content Too Large',
        414 => 'URI Too Long',
        415 => 'Unsupported Media Type',
        416 => 'Range Not Satisfiable',
        417 => 'Expectation Failed',
        418 => 'I\'m a teapot',
        419 => 'Page Expired',
        421 => 'Misdirected Request',
        422 => 'Unprocessable Content',
        423 => 'Locked',
        424 => 'Failed Dependency',
        425 => 'Too Early',
        426 => 'Upgrade Required',
        428 => 'Precondition Required',
        429 => 'Too Many Requests',
        431 => 'Request Header Fields Too Large',
        451 => 'Unavailable For Legal Reasons',
        500 => 'Internal Server Error',
        501 => 'Not Implemented',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
        505 => 'HTTP Version Not Supported',
        506 => 'Variant Also Negotiates',
        507 => 'Insufficient Storage',
        508 => 'Loop Detected',
        510 => 'Not Extended',
        511 => 'Network Authentication Required',
    ];

    /**
     * Define o status da resposta. Não faz nada se os cabeçalhos já foram enviados.
     *
     * @param int $code Código HTTP (100–599).
     */
    public static function send(int $code): void
    {
        if ($code < 100 || $code > 599 || headers::sent()) {
            return;
        }

        headers::status($code);

        $protocol = (string) ($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1');

        if (!preg_match('~^HTTP/\d(\.\d)?$~', $protocol)) {
            $protocol = 'HTTP/1.1';
        }

        headers::set(sprintf('%s %d %s', $protocol, $code, self::text($code)), true, $code);
    }

    /** Descrição do código (ex.: 419 → "Page Expired"). */
    public static function text(int $code): string
    {
        return self::TEXTS[$code] ?? match (intdiv($code, 100)) {
            1       => 'Informational',
            2       => 'Success',
            3       => 'Redirection',
            4       => 'Client Error',
            default => 'Server Error',
        };
    }
}
