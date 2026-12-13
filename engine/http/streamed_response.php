<?php

namespace MUCRM\engine\http;

/**
 * Resposta gerada aos poucos: o callback imprime (echo) e cada pedaço sai na hora, sem
 * juntar tudo na memória.
 *
 *   return res()->stream(function () {
 *       foreach (order::lazy_by_id(2000) as $order) {
 *           echo $order->number, "\n";
 *       }
 *   }, 'pedidos.txt');
 *
 *   // CSV pronto, linha a linha (relatório de 500 mil linhas sem estourar a memória):
 *   return res()->csv(invoice::where_year('issued_at', 2026)->lazy_by_id(2000), 'faturas-2026.csv', [
 *       'number'   => 'Número',
 *       'customer' => 'Cliente',
 *       'total'    => 'Total',
 *   ]);
 *
 * Com nome, o navegador baixa (Content-Disposition: attachment); sem nome, mostra.
 * Manda X-Accel-Buffering: no, para o nginx não segurar a resposta.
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
     * @param callable(): void      $callback Imprime o corpo.
     * @param string|null           $name     Nome do arquivo baixado; null mostra no navegador.
     * @param array<string, string> $headers  Cabeçalhos extras (vencem os calculados).
     */
    public function __construct(callable $callback, ?string $name = null, array $headers = [], int $status = 200)
    {
        $this->callback = $callback;
        $this->name     = $name !== '' ? $name : null;
        $this->headers  = $headers;
        $this->status   = $status;
    }

    /**
     * CSV linha a linha a partir de qualquer iterável (generator do lazy_by_id, array,
     * coleção). Cada linha pode ser array, model ou objeto.
     *
     * @param iterable<mixed>              $rows    As linhas.
     * @param string                       $name    Nome do arquivo.
     * @param array<int|string, string>|null $columns Colunas: ['campo' => 'Título'] ou
     *                                              ['campo', ...]; null usa as chaves da 1ª linha.
     * @param array{delimiter?: string, bom?: bool, escape_formulas?: bool, header?: bool} $options
     *        delimiter: ',' (padrão) ou ';' para o Excel em português; bom: true põe o BOM
     *        UTF-8 (o Excel lê os acentos); escape_formulas: true (padrão) neutraliza
     *        texto começado por = + - @ (injeção de fórmula); header: false tira o cabeçalho.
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

            // Colunas normalizadas para ['campo' => 'Título'].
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

                // A cada bloco, empurra para o cliente.
                if (++$count % 500 === 0) {
                    self::flush_output();
                }
            }

            // Sem linhas: só o cabeçalho, se as colunas foram dadas.
            if ($count === 0 && $header && $map !== null && $map !== []) {
                fputcsv($out, array_map(static fn ($label) => self::cell($label, $escape), array_values($map)), $delimiter, '"', '', "\r\n");
            }

            fclose($out);
        }, $name, $headers);
    }

    /**
     * Cabeçalhos desta resposta.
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

    public function status(): int
    {
        return $this->status;
    }

    public function name(): ?string
    {
        return $this->name;
    }

    /** Envia status e cabeçalhos e roda o callback, que imprime o corpo. */
    public function send(): void
    {
        // O kernel abre um buffer sem limite: sem fechá-lo, tudo ficaria na memória.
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

    /** Empurra o que já foi impresso para o cliente (no CLI, nada a fazer). */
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
     * Valor do campo; aceita 'customer.name' para relação carregada.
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
     * Texto da célula. Datas em 'Y-m-d H:i:s', bool em 1/0, enum pelo valor, array em
     * JSON. Texto começado por = + - @ (ou tab/CR) ganha um apóstrofo na frente, para o
     * Excel não executar como fórmula; números negativos ficam como estão.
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
