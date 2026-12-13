<?php

namespace MUCRM\engine\support\validation;

/**
 * Resultado de uma validação. Os erros ficam aqui, não num estático: dois
 * validator::validate() no mesmo processo (worker, job, importação) não se misturam.
 *
 *   $result = validator::validate($row, ['document' => 'required|cnpj']);
 *
 *   if ($result->fails()) {
 *       $errors[$line] = $result->first();
 *   }
 */
final class result
{
    /**
     * @param array<string, string> $errors    Campo => primeira mensagem de erro do campo.
     * @param array<string, mixed>  $validated Dados das chaves que tinham regra.
     */
    public function __construct(
        private readonly array $errors,
        private readonly array $validated
    ) {
    }

    public function passes(): bool
    {
        return $this->errors === [];
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    /**
     * Uma mensagem por campo, na ordem das regras.
     *
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /** O campo tem erro? */
    public function has(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    /** Erro do campo, ou o primeiro erro de todos sem campo. */
    public function first(?string $field = null): ?string
    {
        if ($field !== null) {
            return $this->errors[$field] ?? null;
        }

        $key = array_key_first($this->errors);

        return $key === null ? null : $this->errors[$key];
    }

    /**
     * Dados das chaves de primeiro nível que tinham regra (para 'items.*.price' vem 'items' inteiro).
     *
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        return $this->validated;
    }
}
