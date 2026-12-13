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
            \MUCRM\engine\http\headers::set("{$key}: {$value}");
        }
    }

    /** Registra um erro de validação para o campo e guarda o valor enviado (old input). */
    public function with_input(string $name, string $message): self
    {
        request()->with_input($name, $message);

        return $this;
    }

    /**
     * Arquivo do servidor para baixar. Devolva com return no handler.
     *
     *   return res()->download(storage_path('app/notas/0042.pdf'), 'nota-0042.pdf');
     *
     * @param array<string, string> $headers Cabeçalhos extras.
     */
    public function download(string $path, ?string $name = null, array $headers = []): \MUCRM\engine\http\file_response
    {
        return new \MUCRM\engine\http\file_response($path, $name, $this->headers + $headers, 'attachment', $this->status);
    }

    /**
     * Arquivo do servidor para abrir no navegador (PDF, imagem), sem forçar o download.
     *
     * @param array<string, string> $headers Cabeçalhos extras.
     */
    public function file(string $path, ?string $name = null, array $headers = []): \MUCRM\engine\http\file_response
    {
        return new \MUCRM\engine\http\file_response($path, $name, $this->headers + $headers, 'inline', $this->status);
    }

    /**
     * Resposta gerada aos poucos: o callback imprime e cada pedaço sai na hora.
     * Com $name, o navegador baixa como arquivo.
     *
     * @param callable(): void      $callback
     * @param array<string, string> $headers
     */
    public function stream(callable $callback, ?string $name = null, array $headers = []): \MUCRM\engine\http\streamed_response
    {
        return new \MUCRM\engine\http\streamed_response($callback, $name, $this->headers + $headers, $this->status);
    }

    /**
     * CSV linha a linha (use com lazy_by_id para relatórios grandes).
     *
     *   return res()->csv(customer::lazy_by_id(), 'clientes.csv', ['id' => 'Código', 'name' => 'Nome'],
     *       ['delimiter' => ';', 'bom' => true]);   // Excel em português
     *
     * @param iterable<mixed>                $rows
     * @param array<int|string, string>|null $columns
     * @param array<string, mixed>           $options delimiter, bom, escape_formulas, header.
     */
    public function csv(iterable $rows, string $name, ?array $columns = null, array $options = []): \MUCRM\engine\http\streamed_response
    {
        return \MUCRM\engine\http\streamed_response::csv($rows, $name, $columns, $options, $this->headers);
    }
}
