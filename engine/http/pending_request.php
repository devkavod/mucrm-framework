<?php

namespace MUCRM\engine\http;

use Exception;
use MUCRM\engine\support\request_context;
use MUCRM\engine\testing\http_fake;

/**
 * Prepara e executa requisições HTTP via cURL (ou pelo http_fake nos testes).
 *
 *   http::timeout(5)->retry(3, 200)->get('https://api.exemplo.com/status');
 */
class pending_request
{
    /** @var array<string, string> */
    protected array $headers = [];

    protected string $bodyFormat = 'json';

    /** Corpo pronto (with_body): vai exatamente assim, sem codificar de novo. */
    protected ?string $rawBody = null;

    /** Tempo máximo da requisição, em segundos (CURLOPT_TIMEOUT). */
    protected int $timeout = 30;

    /** Tempo máximo para abrir a conexão, em segundos. */
    protected int $connect_timeout = 10;

    /** Quantas tentativas no total (1 = sem retentativa). */
    protected int $tries = 1;

    /** Espera base entre tentativas, em milissegundos (cresce a cada tentativa). */
    protected int $retry_delay_ms = 100;

    /**
     * @param array<string, string> $headers
     */
    public function with_headers(array $headers): self
    {
        $this->headers = array_merge($this->headers, $headers);

        return $this;
    }

    public function with_token(string $token, string $type = 'Bearer'): self
    {
        return $this->with_headers(['Authorization' => trim($type . ' ' . $token)]);
    }

    public function as_form(): self
    {
        $this->bodyFormat = 'form';

        return $this;
    }

    /**
     * Envia este corpo exatamente como está (ex.: o JSON que foi assinado). Os dados
     * passados ao post()/put() são ignorados.
     *
     *   http::with_body($json)->post($url);
     */
    public function with_body(string $body, string $contentType = 'application/json'): self
    {
        $this->rawBody = $body;
        $this->headers['Content-Type'] = $contentType;

        return $this;
    }

    /**
     * Tempo máximo da requisição completa, em segundos.
     */
    public function timeout(int $seconds): self
    {
        $this->timeout = max(1, $seconds);

        return $this;
    }

    /**
     * Tempo máximo para abrir a conexão, em segundos.
     */
    public function connect_timeout(int $seconds): self
    {
        $this->connect_timeout = max(1, $seconds);

        return $this;
    }

    /**
     * Quantas tentativas no total e a espera base (ms) entre elas.
     * A espera cresce: 1ª retentativa usa o base, a 2ª o dobro, e assim por diante.
     * Repete em erro de cURL e em status 408, 429, 500, 502, 503 e 504.
     */
    public function retry(int $times, int $sleep_milliseconds = 100): self
    {
        $this->tries           = max(1, $times);
        $this->retry_delay_ms  = max(0, $sleep_milliseconds);

        return $this;
    }

    public function get(string $url, array $query = []): response
    {
        if ($query !== []) {
            $separator = str_contains($url, '?') ? '&' : '?';
            $url .= $separator . http_build_query($query);
        }

        return $this->send('GET', $url);
    }

    public function post(string $url, array $data = []): response
    {
        return $this->send('POST', $url, $data);
    }

    public function put(string $url, array $data = []): response
    {
        return $this->send('PUT', $url, $data);
    }

    public function delete(string $url, array $data = []): response
    {
        return $this->send('DELETE', $url, $data);
    }

    /**
     * @throws Exception Em erro de cURL depois de esgotar as tentativas.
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
     * @throws Exception
     */
    protected function perform(string $method, string $url, array $data = []): response
    {
        $headers = $this->headers;
        $body    = null;

        if ($this->rawBody !== null) {
            $body = $this->rawBody;
            $headers['Content-Length'] = (string) strlen($body);

            // O fake registra os dados: o JSON cru vira array para as asserções de sempre.
            $decoded = json_decode($body, true);
            $data    = is_array($decoded) ? $decoded : [];
        } elseif ($data !== []) {
            if ($this->bodyFormat === 'json') {
                $body = json_encode($data);
                $headers['Content-Type']   = 'application/json';
                $headers['Content-Length'] = (string) strlen((string) $body);
            } else {
                $body = http_build_query($data);
                $headers['Content-Type'] = 'application/x-www-form-urlencoded';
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
                'http.url'    => $url,
            ]
        );
    }

    /**
     * @param array<string, string> $headers
     * @throws Exception
     */
    private function perform_curl(string $method, string $url, array $headers, ?string $body): response
    {
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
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

        curl_close($ch);

        if ($error !== '') {
            throw new Exception('MUCRM Http Error: ' . $error);
        }

        $responseHeaders = is_string($raw) ? substr($raw, 0, $headerSize) : '';
        $responseBody    = is_string($raw) ? substr($raw, $headerSize) : '';

        return new response($responseBody, $statusCode, $responseHeaders);
    }

    protected function is_transient_status(int $status): bool
    {
        return in_array($status, [408, 429, 500, 502, 503, 504], true);
    }

    protected function wait_before_retry(int $attempt): void
    {
        if ($this->retry_delay_ms <= 0) {
            return;
        }

        // Espera crescente: tentativa 1 → base, tentativa 2 → 2× base, ...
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
