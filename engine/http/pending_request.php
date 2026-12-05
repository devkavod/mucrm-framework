<?php

namespace MUCRM\engine\http;

use Exception;

/**
 * Class PendingRequest
 *
 * Classe responsável por preparar e executar requisições HTTP via cURL.
 * Retém headers, corpo e formatações antes da execução final.
 *
 * @package App\mucrm\engine\http
 */
class pending_request
{
    /** @var array Cabeçalhos da requisição */
    protected array $headers = [];

    /** @var string Formato do corpo da requisição ('json' ou 'form') */
    protected string $bodyFormat = 'json';

    /**
     * Adiciona múltiplos cabeçalhos à requisição.
     *
     * @param array $headers
     * @return self
     */
    public function with_headers(array $headers): self
    {
        $this->headers = array_merge($this->headers, $headers);

        return $this;
    }

    /**
     * Define um token de autorização.
     *
     * @param string $token
     * @param string $type
     * @return self
     */
    public function with_token(string $token, string $type = 'Bearer'): self
    {
        return $this->with_headers(['Authorization' => trim($type . ' ' . $token)]);
    }

    /**
     * Define o formato do corpo como formulário tradicional ('application/x-www-form-urlencoded').
     *
     * @return self
     */
    public function as_form(): self
    {
        $this->bodyFormat = 'form';

        return $this;
    }

    /**
     * Executa a requisição do tipo GET.
     *
     * @param string $url URL de destino.
     * @param array $query Parâmetros de query string adicionais.
     * @return Response
     */
    public function get(string $url, array $query = []): Response
    {
        if (!empty($query)) {
            // Corrige para anexar com '?' ou '&' dependendo se a URL já possui parâmetros
            $separator = str_contains($url, '?') ? '&' : '?';
            $url .= $separator . http_build_query($query);
        }

        return $this->send('GET', $url);
    }

    /**
     * Executa a requisição do tipo POST.
     *
     * @param string $url
     * @param array $data
     * @return Response
     */
    public function post(string $url, array $data = []): Response
    {
        return $this->send('POST', $url, $data);
    }

    /**
     * Executa a requisição do tipo PUT.
     *
     * @param string $url
     * @param array $data
     * @return Response
     */
    public function put(string $url, array $data = []): Response
    {
        return $this->send('PUT', $url, $data);
    }

    /**
     * Executa a requisição do tipo DELETE.
     *
     * @param string $url
     * @param array $data
     * @return Response
     */
    public function delete(string $url, array $data = []): Response
    {
        return $this->send('DELETE', $url, $data);
    }

    /**
     * Constrói e envia a requisição cURL final com base nos parâmetros configurados.
     *
     * @param string $method Método HTTP (GET, POST, etc).
     * @param string $url URL de destino.
     * @param array $data Corpo da requisição (payload).
     * @return Response
     * @throws Exception Em caso de erro nativo do cURL.
     */
    protected function send(string $method, string $url, array $data = []): Response
    {
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true); // Traz os headers de resposta
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        // Trata o corpo da requisição
        if (!empty($data)) {
            if ($this->bodyFormat === 'json') {
                $payload = json_encode($data);
                $this->with_headers(['Content-Type' => 'application/json', 'Content-Length' => (string) strlen($payload)]);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            } else {
                $payload = http_build_query($data);
                $this->with_headers(['Content-Type' => 'application/x-www-form-urlencoded']);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }
        }

        // Formata os Headers pro cURL
        if (!empty($this->headers)) {
            $formattedHeaders = [];

            foreach ($this->headers as $key => $value) {
                $formattedHeaders[] = "{$key}: {$value}";
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $formattedHeaders);
        }

        $response   = curl_exec($ch);
        $error      = curl_error($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        curl_close($ch);

        if ($error) {
            throw new Exception("MUCRM Http Error: " . $error);
        }

        // Separa os headers do corpo
        $responseHeaders = substr($response, 0, $headerSize);
        $responseBody    = substr($response, $headerSize);

        return new response($responseBody, $statusCode, $responseHeaders);
    }
}
