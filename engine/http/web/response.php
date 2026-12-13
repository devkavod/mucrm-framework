<?php

namespace MUCRM\engine\http\web;

/**
 * Resposta HTTP. html(), json() e redirect() enviam a resposta e encerram o script.
 *
 * Faz parte da pilha HTTP mínima de http\web (router, request, response e dispatcher).
 * O roteamento da aplicação usa MUCRM\engine\router (facade uri); request e response
 * desta pilha são usados pelo helper module() ao chamar handlers de módulos.
 */
final class response
{
    private int $status = 200;

    /** @var array<string, string> */
    private array $headers = [];

    /** Define o status HTTP. */
    public function status(int $code): self
    {
        $this->status = $code;

        return $this;
    }

    /** Define um cabeçalho da resposta. */
    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    /** Envia HTML e encerra o script. */
    public function html(string $content, ?int $status = null): never
    {
        $this->send($content, 'text/html; charset=UTF-8', $status ?? $this->status);
    }

    /**
     * Envia JSON (sem escapar caracteres Unicode) e encerra o script.
     *
     * @param array<string, mixed> $data   Dados da resposta.
     * @param int                  $status Status HTTP.
     */
    public function json(array $data, int $status = 200): never
    {
        $this->send(json_encode($data, JSON_UNESCAPED_UNICODE), 'application/json; charset=UTF-8', $status);
    }

    /** Redireciona e encerra o script. */
    public function redirect(string $url, int $status = 302): never
    {
        $this->header('Location', $url);
        $this->send('', 'text/html; charset=UTF-8', $status);
    }

    private function send(string $body, string $contentType, int $status): never
    {
        if (!\MUCRM\engine\http\headers::sent()) {
            \MUCRM\engine\http\status::send($status);
            \MUCRM\engine\http\headers::set('Content-Type: ' . $contentType);

            foreach ($this->headers as $name => $value) {
                \MUCRM\engine\http\headers::set($name . ': ' . $value);
            }
        }

        echo $body;

        \MUCRM\engine\core\kernel::terminate();
    }
}
