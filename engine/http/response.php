<?php

namespace MUCRM\engine\http;

/**
 * Class Response
 *
 * Representa a resposta encapsulada de uma chamada HTTP realizada via cURL.
 *
 * @package App\mucrm\engine\http
 */
class response
{
    /** @var string Corpo bruto (raw text) da resposta HTTP */
    protected string $body;

    /** @var int Código de status HTTP retornado (ex: 200, 404, 500) */
    protected int $status;

    /** @var string Cabeçalhos crus (raw headers) da resposta HTTP */
    protected string $headers;

    /**
     * Construtor da classe de Resposta.
     *
     * @param string $body Corpo bruto retornado.
     * @param int $status Código de resposta (HTTP Status).
     * @param string $headers Cabeçalhos da resposta.
     */
    public function __construct(string $body, int $status, string $headers)
    {
        $this->body    = $body;
        $this->status  = $status;
        $this->headers = $headers;
    }

    /**
     * Retorna o corpo da requisição exatamente como foi devolvido pelo servidor.
     *
     * @return string
     */
    public function body(): string
    {
        return $this->body;
    }

    /**
     * Tenta decodificar o corpo da resposta de JSON para Array.
     * Se não for possível, retorna um array vazio.
     *
     * @param string|null $key Chave específica desejada (dot-notation não suportado nesta versão básica).
     * @return mixed Array associativo completo ou apenas o valor da chave solicitada.
     */
    public function json(string $key = null)
    {
        $decoded = json_decode($this->body, true) ?? [];

        if ($key !== null) {
            return $decoded[$key] ?? null;
        }

        return $decoded;
    }

    /**
     * Retorna o código de status HTTP da requisição (ex: 200, 401, 500).
     *
     * @return int
     */
    public function status(): int
    {
        return $this->status;
    }

    /**
     * Verifica se a resposta foi bem-sucedida (status code na faixa dos 200).
     *
     * @return bool True se for entre 200 e 299.
     */
    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Verifica se a resposta retornou um erro (status code a partir de 400).
     *
     * @return bool True se for 400 ou superior.
     */
    public function failed(): bool
    {
        return $this->status >= 400;
    }
}
