<?php

namespace MUCRM\engine\console;

/**
 * Thrown by the generators and by publish when a destination file already exists.
 * Nothing was written: generation is all or nothing.
 */
final class files_exist_exception extends \RuntimeException
{
    /** @param list<string> $files Paths relative to the project root. */
    public function __construct(public readonly array $files)
    {
        parent::__construct(
            "Could not generate the files.\n\n"
            . "These files already exist:\n\n"
            . implode("\n", array_map(static fn (string $file): string => '- ' . $file, $files)) . "\n\n"
            . 'No file was changed.'
        );
    }
}
