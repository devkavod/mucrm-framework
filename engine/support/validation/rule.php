<?php

namespace MUCRM\engine\support\validation;

/**
 * Regra de validação do app, passada como objeto na lista de regras.
 *
 *   final class active_customer implements rule
 *   {
 *       public function passes(mixed $value, string $attribute, array $data): bool
 *       {
 *           return customer::where('id', $value)->where('status', 'active')->exists();
 *       }
 *
 *       public function message(): string
 *       {
 *           return 'O cliente escolhido em :attribute não está ativo.';
 *       }
 *   }
 *
 *   request()->check(['customer_id' => ['required', 'integer', new active_customer()]]);
 */
interface rule
{
    /**
     * @param mixed                $value     Valor do campo.
     * @param string               $attribute Caminho do campo (ex.: 'items.0.price').
     * @param array<string, mixed> $data      Todos os dados em validação.
     */
    public function passes(mixed $value, string $attribute, array $data): bool;

    /** Mensagem de erro; aceita :attribute. */
    public function message(): string;
}
