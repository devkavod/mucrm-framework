<?php

namespace MUCRM\engine\schema;

/**
 * Validação de nomes de tabelas, colunas e índices usados no DDL.
 */
final class identifier
{
    /**
     * Valida um nome de tabela, coluna ou índice (letras, números e _, sem começar
     * por número).
     *
     * @param string $name  Nome a validar.
     * @param string $label Descrição usada na mensagem de erro.
     * @return string O nome sem espaços nas pontas.
     * @throws builder_exception Se o nome for inválido.
     */
    public static function assert(string $name, string $label = 'identificador'): string
    {
        $name = trim($name);

        if ($name === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new builder_exception("{$label} inválido: [{$name}]");
        }

        return $name;
    }
}
