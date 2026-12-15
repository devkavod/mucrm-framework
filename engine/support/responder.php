<?php

namespace MUCRM\engine\support;

/**
 * Fluent builder for outgoing HTTP responses (MUCRM v3).
 *
 * Usage:
 *   res()->status(201)->json(['ok' => true]);
 *   res()->success('Saved.')->to('dashboard');
 *   res()->error('Could not process.')->back();
 */
class responder
{
    protected int $status = 200;

    /** @var array<string, string> */
    protected array $headers = [];

    /**
     * Sets the HTTP status code of the response.
     */
    public function status(int $code): self
    {
        $this->status = $code;

        return $this;
    }

    /**
     * Adds (or overwrites) an HTTP header.
     */
    public function header(string $key, string $value): self
    {
        $this->headers[$key] = $value;

        return $this;
    }

    /**
     * Sets a flash message on the session (same contract as request::message).
     *
     * @param string $text Message to show.
     * @param string $type Alert type (success, error, warning, info).
     */
    public function message(string $text, string $type = 'success'): self
    {
        request()->message($text, $type);

        return $this;
    }

    /**
     * Success flash.
     */
    public function success(string $text): self
    {
        return $this->message($text, 'success');
    }

    /**
     * Error flash.
     */
    public function error(string $text): self
    {
        return $this->message($text, 'error');
    }

    /**
     * Warning flash.
     */
    public function warning(string $text): self
    {
        return $this->message($text, 'warning');
    }

    /**
     * Info flash.
     */
    public function info(string $text): self
    {
        return $this->message($text, 'info');
    }

    /**
     * Redirects to a named route (or a safe path/URL via request::redirect).
     *
     * @return never
     */
    public function to(string $uriName, array $params = []): never
    {
        $this->prepare_redirect();
        request()->redirect($uriName, $params);
    }

    /**
     * Redirects back to the previous page (with Referer checks) or a named route.
     *
     * @return never
     */
    public function back(?string $routeName = null, array $params = []): never
    {
        $this->prepare_redirect();
        request()->back($routeName, $params);
    }

    /**
     * Sends JSON and ends the request.
     *
     * @param mixed    $data   Data to serialize.
     * @param int|null $status HTTP status; null uses the one set on the responder.
     */
    public function json(mixed $data, ?int $status = null): never
    {
        request()->json($data, $status ?? $this->status, $this->headers);
    }

    /**
     * Applies headers and the HTTP status before a redirect.
     */
    protected function prepare_redirect(): void
    {
        $this->apply_headers();
        \MUCRM\engine\http\status::send($this->status === 200 ? 302 : $this->status);
    }

    /**
     * Applies the registered headers.
     */
    protected function apply_headers(): void
    {
        foreach ($this->headers as $key => $value) {
            \MUCRM\engine\http\headers::set("{$key}: {$value}");
        }
    }

    /** Records a validation error for the field and keeps the submitted value (old input). */
    public function with_input(string $name, string $message): self
    {
        request()->with_input($name, $message);

        return $this;
    }

    /**
     * A server file to download. Return it from the handler.
     *
     *   return res()->download(storage_path('app/notas/0042.pdf'), 'nota-0042.pdf');
     *
     * @param array<string, string> $headers Extra headers.
     */
    public function download(string $path, ?string $name = null, array $headers = []): \MUCRM\engine\http\file_response
    {
        return new \MUCRM\engine\http\file_response($path, $name, $this->headers + $headers, 'attachment', $this->status);
    }

    /**
     * A server file to open in the browser (PDF, image), without forcing a download.
     *
     * @param array<string, string> $headers Extra headers.
     */
    public function file(string $path, ?string $name = null, array $headers = []): \MUCRM\engine\http\file_response
    {
        return new \MUCRM\engine\http\file_response($path, $name, $this->headers + $headers, 'inline', $this->status);
    }

    /**
     * A response built in pieces: the callback prints and each chunk goes out immediately.
     * With $name, the browser downloads it as a file.
     *
     * @param callable(): void      $callback
     * @param array<string, string> $headers
     */
    public function stream(callable $callback, ?string $name = null, array $headers = []): \MUCRM\engine\http\streamed_response
    {
        return new \MUCRM\engine\http\streamed_response($callback, $name, $this->headers + $headers, $this->status);
    }

    /**
     * CSV row by row (use with lazy_by_id for large reports).
     *
     *   return res()->csv(customer::lazy_by_id(), 'clientes.csv', ['id' => 'Código', 'name' => 'Nome'],
     *       ['delimiter' => ';', 'bom' => true]);   // Excel in Portuguese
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
