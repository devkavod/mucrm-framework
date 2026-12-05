<?php

namespace MUCRM\engine\http;

/**
 * Cliente HTTP fluente para chamadas a serviços externos (baseado em cURL).
 *
 *   $response = http::with_headers(['Accept' => 'application/json'])
 *       ->post('https://api.exemplo.com/pedidos', ['id' => 10]);
 *
 *   if ($response->successful()) {
 *       $dados = $response->json();
 *   }
 */
class http
{
    /**
     * Inicia uma nova requisição anexando cabeçalhos (headers) personalizados.
     *
     * @param array $headers Array associativo de headers (Ex: ['Accept' => 'application/json'])
     * @return pending_request
     */
    public static function with_headers(array $headers): pending_request
    {
        return (new pending_request())->with_headers($headers);
    }

    /**
     * Define um token de autorização para a requisição.
     *
     * @param string $token O token de autenticação.
     * @param string $type O tipo do token (padrão: Bearer).
     * @return pending_request
     */
    public static function with_token(string $token, string $type = 'Bearer'): pending_request
    {
        return (new pending_request())->with_token($token, $type);
    }

    /**
     * Define que o corpo da requisição será enviado como 'application/x-www-form-urlencoded'.
     *
     * @return pending_request
     */
    public static function as_form(): pending_request
    {
        return (new pending_request())->as_form();
    }

    /**
     * Realiza uma requisição GET.
     *
     * @param string $url A URL de destino.
     * @param array $query Parâmetros opcionais para anexar na query string da URL.
     * @return response
     */
    public static function get(string $url, array $query = []): response
    {
        return (new pending_request())->get($url, $query);
    }

    /**
     * Realiza uma requisição POST.
     *
     * @param string $url A URL de destino.
     * @param array $data O corpo (payload) da requisição.
     * @return response
     */
    public static function post(string $url, array $data = []): response
    {
        return (new pending_request())->post($url, $data);
    }
}
