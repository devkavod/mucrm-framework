<?php

namespace MUCRM\engine\support\validation;

/**
 * Model for a validation rule of the app. The object goes in the list of rules.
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
     * Tells whether the value is valid.
     *
     * @param mixed                $value     Field value.
     * @param string               $attribute Field path (e.g. 'items.0.price').
     * @param array<string, mixed> $data      All data being validated.
     */
    public function passes(mixed $value, string $attribute, array $data): bool;

    /** Returns the error message. :attribute becomes the field name. */
    public function message(): string;
}
