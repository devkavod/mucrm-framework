<?php

namespace MUCRM\engine\support\validation;

/**
 * Result of one validation: the errors and the data that passed. Each call has its own result, so two
 * validations in the same process (queue worker, import) do not mix.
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
     * @param array<string, string> $errors    Field => first error message for that field.
     * @param array<string, mixed>  $validated Data for the keys that had a rule.
     */
    public function __construct(
        private readonly array $errors,
        private readonly array $validated
    ) {
    }

    /** true when there is no error. */
    public function passes(): bool
    {
        return $this->errors === [];
    }

    /** true when at least one field has an error. */
    public function fails(): bool
    {
        return $this->errors !== [];
    }

    /**
     * Returns the errors: field => message (the first one of each field).
     *
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Tells whether the field has an error. */
    public function has(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    /** Returns the error of the field, or the first of all when no field is given; null when there is none. */
    public function first(?string $field = null): ?string
    {
        if ($field !== null) {
            return $this->errors[$field] ?? null;
        }

        $key = array_key_first($this->errors);

        return $key === null ? null : $this->errors[$key];
    }

    /**
     * Returns the data of the fields that had a rule (for 'items.*.price', the whole 'items' value).
     *
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        return $this->validated;
    }
}
