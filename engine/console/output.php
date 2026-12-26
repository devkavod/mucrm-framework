<?php

namespace MUCRM\engine\console;

/**
 * Where the commands print their messages.
 *
 * - output::cli():    prints on the terminal, with the errors on STDERR (the error output).
 * - output::buffer(): keeps the messages in memory, marked 'out' or 'err',
 *                     for a web page that runs commands (e.g. MUCRM Studio).
 *
 * Commands never use echo/STDERR directly: the STDIN/STDOUT/STDERR constants
 * only exist on the terminal and stop a web page with an error.
 */
final class output
{
    public const OUT = 'out';
    public const ERR = 'err';

    /** @var list<array{stream: string, text: string}> Messages kept in memory. */
    private array $lines = [];

    /** @var resource|null Error output of the terminal. */
    private $stderr = null;

    private function __construct(private readonly bool $buffered)
    {
    }

    /** Prints on the terminal. */
    public static function cli(): self
    {
        $output         = new self(false);
        $output->stderr = fopen('php://stderr', 'w') ?: null;

        return $output;
    }

    /** Keeps the messages in memory, for a web page. */
    public static function buffer(): self
    {
        return new self(true);
    }

    /** Prints a normal line. */
    public function line(string $text = ''): void
    {
        if ($this->buffered) {
            $this->lines[] = ['stream' => self::OUT, 'text' => $text];

            return;
        }

        echo $text . "\n";
    }

    /** Prints an error line. */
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
     * Returns the messages kept in memory (only with buffer()).
     *
     * @return list<array{stream: string, text: string}>
     */
    public function lines(): array
    {
        return $this->lines;
    }
}
