<?php

namespace MUCRM\engine\console;

/**
 * Output for console commands.
 *
 * - output::cli():    normal terminal output (echo, as it always was) and errors on STDERR.
 * - output::buffer(): keeps the messages in memory, marked 'out' or 'err',
 *                     for whoever runs commands from web PHP (e.g. MUCRM Studio).
 *
 * Commands never use echo/STDERR directly: the STDIN/STDOUT/STDERR constants
 * only exist in the PHP CLI and cause a fatal error in web PHP.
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

    /** Terminal: stdout via echo and errors on php://stderr. */
    public static function cli(): self
    {
        $output         = new self(false);
        $output->stderr = fopen('php://stderr', 'w') ?: null;

        return $output;
    }

    /** Memory: for running from web PHP. */
    public static function buffer(): self
    {
        return new self(true);
    }

    /** Normal output (one line). */
    public function line(string $text = ''): void
    {
        if ($this->buffered) {
            $this->lines[] = ['stream' => self::OUT, 'text' => $text];

            return;
        }

        echo $text . "\n";
    }

    /** Error output (one line). */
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
     * Stored messages (buffer mode only).
     *
     * @return list<array{stream: string, text: string}>
     */
    public function lines(): array
    {
        return $this->lines;
    }
}
