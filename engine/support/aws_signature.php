<?php

namespace MUCRM\engine\support;

/**
 * Signs requests to Amazon (AWS Signature V4) without installing the Amazon package. The
 * signature proves who is calling. Used by the S3 client and the SES mail driver.
 *
 *   $auth = aws_signature::authorization($key, $secret, 'sa-east-1', 'ses',
 *       'POST', '/v2/email/outbound-emails', '', $headers, hash('sha256', $body), time());
 *
 *   // Presigned link (S3): the signature goes in the address itself, so a browser can open it.
 *   $query = aws_signature::presigned_query($key, $secret, 'us-east-1', 's3',
 *       'GET', 'minha-loja.s3.amazonaws.com', '/notas/0042.pdf', [], 600, time());
 */
final class aws_signature
{
    /** Maximum lifetime of an AWS presigned link: 7 days. */
    public const MAX_EXPIRES = 604800;

    /**
     * Builds the Authorization header of a request.
     *
     * @param array<string, string> $headers Signed headers (include host and x-amz-date).
     * @param string                $uri     Path, already encoded for a URL.
     * @param string                $query   Query string from canonical_query() ('' when there is none).
     */
    public static function authorization(
        string $key,
        string $secret,
        string $region,
        string $service,
        string $method,
        string $uri,
        string $query,
        array $headers,
        string $payloadHash,
        int $time
    ): string {
        [$signature, $scope, $signedHeaders] = self::sign($secret, $region, $service, $method, $uri, $query, $headers, $payloadHash, $time);

        return "AWS4-HMAC-SHA256 Credential={$key}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}";
    }

    /**
     * Builds the query string of a presigned link (X-Amz-Algorithm ... X-Amz-Signature), already
     * sorted and encoded. Of the headers, only the host is signed, and the body is not (UNSIGNED-PAYLOAD),
     * as AWS requires for browser links.
     *
     * @param array<string, string> $params  Extra parameters signed along with it
     *                                       (for example response-content-disposition).
     * @param int                   $expires Lifetime in seconds (1 to 604800).
     */
    public static function presigned_query(
        string $key,
        string $secret,
        string $region,
        string $service,
        string $method,
        string $host,
        string $uri,
        array $params,
        int $expires,
        int $time
    ): string {
        if ($expires < 1 || $expires > self::MAX_EXPIRES) {
            throw new \InvalidArgumentException('O link pré-assinado vale de 1 segundo a 7 dias.');
        }

        $scope = gmdate('Ymd', $time) . "/{$region}/{$service}/aws4_request";

        $params['X-Amz-Algorithm']     = 'AWS4-HMAC-SHA256';
        $params['X-Amz-Credential']    = "{$key}/{$scope}";
        $params['X-Amz-Date']          = gmdate('Ymd\THis\Z', $time);
        $params['X-Amz-Expires']       = (string) $expires;
        $params['X-Amz-SignedHeaders'] = 'host';

        $query = self::canonical_query($params);

        [$signature] = self::sign($secret, $region, $service, $method, $uri, $query, ['host' => $host], 'UNSIGNED-PAYLOAD', $time);

        return $query . '&X-Amz-Signature=' . $signature;
    }

    /**
     * Builds the query string the way AWS wants it for the signature: names and values encoded
     * (RFC 3986) and in alphabetical order.
     *
     * @param array<string, string> $params
     */
    public static function canonical_query(array $params): string
    {
        $encoded = [];

        foreach ($params as $name => $value) {
            $encoded[rawurlencode((string) $name)] = rawurlencode((string) $value);
        }

        ksort($encoded, SORT_STRING);

        $pairs = [];

        foreach ($encoded as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }

        return implode('&', $pairs);
    }

    /**
     * Calculates the signature.
     *
     * @param array<string, string> $headers
     * @return array{0: string, 1: string, 2: string} Signature, scope (date/region/service), and the signed header names.
     */
    private static function sign(
        string $secret,
        string $region,
        string $service,
        string $method,
        string $uri,
        string $query,
        array $headers,
        string $payloadHash,
        int $time
    ): array {
        $headers = array_change_key_case($headers, CASE_LOWER);
        ksort($headers);

        $canonicalHeaders = '';

        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim((string) preg_replace('/\s+/', ' ', (string) $value)) . "\n";
        }

        $signedHeaders    = implode(';', array_keys($headers));
        $canonicalRequest = implode("\n", [$method, $uri, $query, $canonicalHeaders, $signedHeaders, $payloadHash]);

        $date  = gmdate('Ymd', $time);
        $scope = "{$date}/{$region}/{$service}/aws4_request";

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            gmdate('Ymd\THis\Z', $time),
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        // The signing key is made in steps, each one signing the next: date, region, service, 'aws4_request'.
        $signingKey = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', $service,
                hash_hmac('sha256', $region,
                    hash_hmac('sha256', $date, 'AWS4' . $secret, true),
                true),
            true),
        true);

        return [hash_hmac('sha256', $stringToSign, $signingKey), $scope, $signedHeaders];
    }
}
