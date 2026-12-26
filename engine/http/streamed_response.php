<?php

namespace MUCRM\engine\http;

/**
 * A response sent in pieces: the function prints (echo) and each piece goes to the browser
 * right away, without keeping everything in memory.
 *
 *   return res()->stream(function () {
 *       foreach (order::lazy_by_id(2000) as $order) {
 *           echo $order->number, "\n";
 *       }
 *   }, 'orders.txt');
 *
 *   // A ready CSV, row by row (500 thousand rows without using up the memory):
 *   return res()->csv(invoice::where_year('issued_at', 2026)->lazy_by_id(2000), 'invoices-2026.csv', [
 *       'number'   => 'Number',
 *       'customer' => 'Customer',
 *       'total'    => 'Total',
 *   ]);
 *
 * With a name, the browser downloads it (Content-Disposition: attachment); without one, it displays it.
 * Sends X-Accel-Buffering: no, so nginx does not hold the response.
 */
final class streamed_response implements responsable
{
    /** @var callable(): void */
    private $callback;

    private ?string $name;
    private int $status;

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param callable(): void      $callback Prints the body.
     * @param string|null           $name     Downloaded file name; null displays it in the browser.
     * @param array<string, string> $headers  Extra headers (they win over the computed ones).
     */
    public function __construct(callable $callback, ?string $name = null, array $headers = [], int $status = 200)
    {
        $this->callback = $callback;
        $this->name     = $name !== '' ? $name : null;
        $this->headers  = $headers;
        $this->status   = $status;
    }

    /**
     * CSV sent row by row, from anything a foreach accepts (lazy_by_id(), array, collection).
     * Each row can be an array, a model, or an object.
     *
     * @param iterable<mixed>              $rows    The rows.
     * @param string                       $name    File name.
     * @param array<int|string, string>|null $columns Columns: ['field' => 'Title'] or
     *                                              ['field', ...]; null uses the keys of the first row.
     * @param array{delimiter?: string, bom?: bool, escape_formulas?: bool, header?: bool} $options
     *        delimiter: ',' (default) or ';' for Excel in languages that use semicolons; bom: true
     *        writes 3 bytes at the start that make Excel read the accents; escape_formulas: true
     *        (default) keeps Excel from running text that starts with = + - @; header: false drops
     *        the titles.
     */
    public static function csv(iterable $rows, string $name, ?array $columns = null, array $options = [], array $headers = []): self
    {
        $delimiter = (string) ($options['delimiter'] ?? ',');
        $bom       = (bool) ($options['bom'] ?? false);
        $escape    = (bool) ($options['escape_formulas'] ?? true);
        $header    = (bool) ($options['header'] ?? true);

        if (strlen($delimiter) !== 1) {
            throw new \InvalidArgumentException('O separador do CSV precisa ser um caractere.');
        }

        $headers += ['Content-Type' => 'text/csv; charset=UTF-8'];

        return new self(static function () use ($rows, $columns, $delimiter, $bom, $escape, $header): void {
            $out = fopen('php://output', 'wb');

            if ($bom) {
                fwrite($out, "\xEF\xBB\xBF");
            }

            // Turn the columns into ['field' => 'Title'], whichever way they were written.
            $map = null;

            if ($columns !== null) {
                $map = [];

                foreach ($columns as $key => $label) {
                    $map[is_int($key) ? (string) $label : (string) $key] = (string) $label;
                }
            }

            $count = 0;

            foreach ($rows as $row) {
                $data = self::row_to_array($row);

                if ($map === null) {
                    $map = array_combine(array_map('strval', array_keys($data)), array_map('strval', array_keys($data)));
                }

                if ($count === 0 && $header) {
                    fputcsv($out, array_map(static fn ($label) => self::cell($label, $escape), array_values($map)), $delimiter, '"', '', "\r\n");
                }

                $line = [];

                foreach (array_keys($map) as $key) {
                    $line[] = self::cell(self::value_of($data, $key), $escape);
                }

                fputcsv($out, $line, $delimiter, '"', '', "\r\n");

                // Every 500 rows, send what is ready to the browser.
                if (++$count % 500 === 0) {
                    self::flush_output();
                }
            }

            // No rows: only the header, if the columns were given.
            if ($count === 0 && $header && $map !== null && $map !== []) {
                fputcsv($out, array_map(static fn ($label) => self::cell($label, $escape), array_values($map)), $delimiter, '"', '', "\r\n");
            }

            fclose($out);
        }, $name, $headers);
    }

    /**
     * Headers for this response.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        $headers = [
            'Content-Type'      => $this->name !== null ? file_response::mime_for($this->name) : 'text/html; charset=UTF-8',
            'Cache-Control'     => 'no-cache, private',
            'X-Accel-Buffering' => 'no',
        ];

        if ($this->name !== null) {
            $headers['Content-Disposition'] = file_response::disposition('attachment', $this->name);
        }

        foreach ($this->headers as $key => $value) {
            $headers[$key] = $value;
        }

        return $headers;
    }

    /** HTTP status of the response. */
    public function status(): int
    {
        return $this->status;
    }

    /** Name of the downloaded file, or null when it opens in the browser. */
    public function name(): ?string
    {
        return $this->name;
    }

    /** Sends the status and headers and runs the callback, which prints the body. */
    public function send(): void
    {
        // Release the session lock: during a long report, the visitor's other tabs keep working.
        // $_SESSION can still be read, but what the callback writes to it is not saved.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // The kernel keeps all output in memory: close that, so each piece goes straight out.
        if (PHP_SAPI !== 'cli') {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        if (!headers::sent()) {
            status::send($this->status);

            foreach ($this->headers() as $key => $value) {
                headers::set($key . ': ' . $value);
            }
        }

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            return;
        }

        ($this->callback)();

        self::flush_output();
    }

    /** Sends what was already printed to the browser (on the command line, does nothing). */
    public static function flush_output(): void
    {
        if (PHP_SAPI !== 'cli') {
            flush();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function row_to_array(mixed $row): array
    {
        if (is_array($row)) {
            return $row;
        }

        if (is_object($row) && method_exists($row, 'to_array')) {
            return (array) $row->to_array();
        }

        if (is_object($row)) {
            return get_object_vars($row);
        }

        return [(string) $row];
    }

    /**
     * Field value; accepts 'customer.name' for a loaded relation.
     *
     * @param array<string, mixed> $data
     */
    private static function value_of(array $data, string $key): mixed
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        $value = $data;

        foreach (explode('.', $key) as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];
            } elseif (is_object($value) && isset($value->{$segment})) {
                $value = $value->{$segment};
            } else {
                return null;
            }
        }

        return $value;
    }

    /**
     * Cell text. Dates as 'Y-m-d H:i:s', bool as 1/0, enum by its value, array as
     * JSON. Text starting with = + - @ (or tab/CR) gets a leading apostrophe so Excel
     * does not run it as a formula; negative numbers stay as they are.
     */
    private static function cell(mixed $value, bool $escape): string
    {
        $text = match (true) {
            $value === null                       => '',
            is_bool($value)                       => $value ? '1' : '0',
            $value instanceof \DateTimeInterface  => $value->format('Y-m-d H:i:s'),
            $value instanceof \BackedEnum         => (string) $value->value,
            $value instanceof \UnitEnum           => $value->name,
            is_array($value)                      => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
            is_object($value) && method_exists($value, '__toString') => (string) $value,
            is_object($value)                     => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
            default                               => (string) $value,
        };

        if ($escape && $text !== '' && !is_numeric($text) && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $text = "'" . $text;
        }

        return $text;
    }
}
