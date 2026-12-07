<?php

namespace MUCRM\engine\console;

/**
 * Lançada pelos geradores e pelo publish quando algum arquivo de destino já existe.
 * Nada foi gravado: a geração é tudo ou nada.
 */
final class files_exist_exception extends \RuntimeException
{
    /** @param list<string> $files Caminhos relativos à raiz do projeto. */
    public function __construct(public readonly array $files)
    {
        parent::__construct(
            "Não foi possível gerar os arquivos.\n\n"
            . "Os seguintes arquivos já existem:\n\n"
            . implode("\n", array_map(static fn (string $file): string => '- ' . $file, $files)) . "\n\n"
            . 'Nenhum arquivo foi alterado.'
        );
    }
}
