<?php

namespace MUCRM\engine\console;

/**
 * Saída dos comandos de console.
 *
 * - output::cli():    saída normal no terminal (echo, como sempre foi) e erros em STDERR.
 * - output::buffer(): guarda as mensagens em memória, marcadas como 'out' ou 'err',
 *                     para quem executa os comandos pelo PHP web (ex.: MUCRM Studio).
 *
 * Os comandos nunca usam echo/STDERR diretamente: as constantes STDIN/STDOUT/STDERR
 * só existem no PHP CLI e causam erro fatal no PHP web.
 */
final class output
{
    public const OUT = 'out';
    public const ERR = 'err';

    /** @var list<array{stream: string, text: string}> */
    private array $lines = [];

    /** @var resource|null */
    private $stderr = null;

    private function __construct(private readonly bool $buffered)
    {
    }

    /** Terminal: stdout via echo e erros em php://stderr. */
    public static function cli(): self
    {
        $output         = new self(false);
        $output->stderr = fopen('php://stderr', 'w') ?: null;

        return $output;
    }

    /** Memória: para execução pelo PHP web. */
    public static function buffer(): self
    {
        return new self(true);
    }

    /** Saída normal (uma linha). */
    public function line(string $text = ''): void
    {
        if ($this->buffered) {
            $this->lines[] = ['stream' => self::OUT, 'text' => $text];

            return;
        }

        echo $text . "\n";
    }

    /** Saída de erro (uma linha). */
    public function error(string $text): void
    {
        if ($this->buffered) {
            $this->lines[] = ['stream' => self::ERR, 'text' => $text];

            return;
        }

        if ($this->stderr !== null) {
            fwrite($this->stderr, $text . "\n");
        }
    }

    /**
     * Mensagens guardadas (somente no modo buffer).
     *
     * @return list<array{stream: string, text: string}>
     */
    public function lines(): array
    {
        return $this->lines;
    }
}
