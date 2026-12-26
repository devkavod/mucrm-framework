<?php

namespace MUCRM\engine\support;

/**
 * Builds the answer to the browser or API client. Returned by the res() helper.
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
     * Sets the HTTP status code of the answer (200, 201, 404...).
     */
    public function status(int $code): self
    {
        $this->status = $code;

        return $this;
    }

    /**
     * Adds an HTTP header, or replaces it.
     */
    public function header(string $key, string $value): self
    {
        $this->headers[$key] = $value;

        return $this;
    }

    /**
     * Sets the message shown once, on the next page.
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
     * Success message for the next page.
     */
    public function success(string $text): self
    {
        return $this->message($text, 'success');
    }

    /**
     * Error message for the next page.
     */
    public function error(string $text): self
    {
        return $this->message($text, 'error');
    }

    /**
     * Warning message for the next page.
     */
    public function warning(string $text): self
    {
        return $this->message($text, 'warning');
    }

    /**
     * Information message for the next page.
     */
    public function info(string $text): self
    {
        return $this->message($text, 'info');
    }

    /**
     * Redirects to a named route, or to a path or URL of this same site, and ends the request.
     *
     * @return never
     */
    public function to(string $uriName, array $params = []): never
    {
        $this->prepare_redirect();
        request()->redirect($uriName, $params);
    }

    /**
     * Redirects to the given route or, without one, to the previous page (if it is on this site).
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
     * @param mixed    $data   Data to send (array or object), or text that is already JSON.
     * @param int|null $status HTTP status; null uses the one from status().
     */
    public function json(mixed $data, ?int $status = null): never
    {
        request()->json($data, $status ?? $this->status, $this->headers);
    }

    /**
     * Sends the headers and the status before a redirect.
     */
    protected function prepare_redirect(): void
    {
        $this->apply_headers();
        \MUCRM\engine\http\status::send($this->status === 200 ? 302 : $this->status);
    }

    /**
     * Sends the headers added with header().
     */
    protected function apply_headers(): void
    {
        foreach ($this->headers as $key => $value) {
            \MUCRM\engine\http\headers::set("{$key}: {$value}");
        }
    }

    /** Keeps the error message of a field and what the user typed in it, to show both on the next page. */
    public function with_input(string $name, string $message): self
    {
        request()->with_input($name, $message);

        return $this;
    }

    /**
     * Sends a file of the server as a download. Return it from the handler.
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
     * Sends a file of the server to open in the browser (PDF, image), without downloading.
     *
     * @param array<string, string> $headers Extra headers.
     */
    public function file(string $path, ?string $name = null, array $headers = []): \MUCRM\engine\http\file_response
    {
        return new \MUCRM\engine\http\file_response($path, $name, $this->headers + $headers, 'inline', $this->status);
    }

    /**
     * Sends the answer in pieces: what the callback prints goes out right away, without waiting
     * for the end. With $name, the browser downloads it as a file.
     *
     * @param callable(): void      $callback
     * @param array<string, string> $headers
     */
    public function stream(callable $callback, ?string $name = null, array $headers = []): \MUCRM\engine\http\streamed_response
    {
        return new \MUCRM\engine\http\streamed_response($callback, $name, $this->headers + $headers, $this->status);
    }

    /**
     * Sends a CSV file, one row at a time, so a large report does not fill the memory (use it
     * with lazy_by_id()).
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
