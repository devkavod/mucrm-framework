<?php

namespace MUCRM\engine\support\validation;

/**
 * Result of one validation. Errors live here, not on a static: two
 * validator::validate() calls in the same process (worker, job, import) do not mix.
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

    public function passes(): bool
    {
        return $this->errors === [];
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    /**
     * One message per field, in rule order.
     *
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Does the field have an error? */
    public function has(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    /** Error for the field, or the first error of all when no field is given. */
    public function first(?string $field = null): ?string
    {
        if ($field !== null) {
            return $this->errors[$field] ?? null;
        }

        $key = array_key_first($this->errors);

        return $key === null ? null : $this->errors[$key];
    }

    /**
     * Data for the top-level keys that had a rule (for 'items.*.price', the whole 'items' value).
     *
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        return $this->validated;
    }
}
