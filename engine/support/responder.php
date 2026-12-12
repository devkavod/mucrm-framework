<?php

namespace MUCRM\engine\support;

/**
 * builder fluente de respostas HTTP de saída (MUCRM v3).
 *
 * Uso:
 *   res()->status(201)->json(['ok' => true]);
 *   res()->success('Salvo com sucesso!')->to('dashboard');
 *   res()->error('Erro ao processar')->back();
 */
class responder
{
    protected int $status = 200;

    /** @var array<string, string> */
    protected array $headers = [];

    /**
     * Define o código de status HTTP da resposta.
     */
    public function status(int $code): self
    {
        $this->status = $code;

        return $this;
    }

    /**
     * Adiciona (ou sobrescreve) um cabeçalho HTTP.
     */
    public function header(string $key, string $value): self
    {
        $this->headers[$key] = $value;

        return $this;
    }

    /**
     * Define uma mensagem flash na sessão (mesmo contrato de request::message).
     *
     * @param string $text Mensagem a ser exibida.
     * @param string $type Tipo do alerta (success, error, warning, info).
     */
    public function message(string $text, string $type = 'success'): self
    {
        request()->message($text, $type);

        return $this;
    }

    /**
     * Flash de sucesso.
     */
    public function success(string $text): self
    {
        return $this->message($text, 'success');
    }

    /**
     * Flash de erro.
     */
    public function error(string $text): self
    {
        return $this->message($text, 'error');
    }

    /**
     * Flash de aviso.
     */
    public function warning(string $text): self
    {
        return $this->message($text, 'warning');
    }

    /**
     * Flash de informação.
     */
    public function info(string $text): self
    {
        return $this->message($text, 'info');
    }

    /**
     * Redireciona para uma rota nomeada (ou path/URL segura via request::redirect).
     *
     * @return never
     */
    public function to(string $uriName, array $params = []): never
    {
        $this->prepare_redirect();
        request()->redirect($uriName, $params);
    }

    /**
     * Redireciona para a página anterior (com validação de Referer) ou rota nomeada.
     *
     * @return never
     */
    public function back(?string $routeName = null, array $params = []): never
    {
        $this->prepare_redirect();
        request()->back($routeName, $params);
    }

    /**
     * Emite JSON e encerra a requisição.
     *
     * @param mixed    $data   Dados a serializar.
     * @param int|null $status Status HTTP; null usa o definido no responder.
     */
    public function json(mixed $data, ?int $status = null): never
    {
        request()->json($data, $status ?? $this->status, $this->headers);
    }

    /**
     * Aplica cabeçalhos e status HTTP antes de um redirect.
     */
    protected function prepare_redirect(): void
    {
        $this->apply_headers();
        \MUCRM\engine\http\status::send($this->status === 200 ? 302 : $this->status);
    }

    /**
     * Aplica os cabeçalhos registrados.
     */
    protected function apply_headers(): void
    {
        foreach ($this->headers as $key => $value) {
            header("{$key}: {$value}");
        }
    }

    /** Registra um erro de validação para o campo e guarda o valor enviado (old input). */
    public function with_input(string $name, string $message): self
    {
        request()->with_input($name, $message);

        return $this;
    }
}
