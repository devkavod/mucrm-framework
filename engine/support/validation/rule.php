<?php

namespace MUCRM\engine\support\validation;

/**
 * An app validation rule, passed as an object in the rules list.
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
 *           return 'The customer chosen for :attribute is not active.';
 *       }
 *   }
 *
 *   request()->check(['customer_id' => ['required', 'integer', new active_customer()]]);
 */
interface rule
{
    /**
     * @param mixed                $value     Field value.
     * @param string               $attribute Field path (e.g. 'items.0.price').
     * @param array<string, mixed> $data      All data being validated.
     */
    public function passes(mixed $value, string $attribute, array $data): bool;

    /** Error message; accepts :attribute. */
    public function message(): string;
}
