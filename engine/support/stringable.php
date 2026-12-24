<?php

namespace MUCRM\engine\support;

use JsonSerializable;

/**
 * Fluent, immutable wrapper for string work.
 *
 * Created by the str('text') helper. Each method returns a NEW instance,
 * so the original value never changes. The transforms reuse
 * {@see str} — the logic is not copied here.
 *
 *   str('  Relatório Mensal  ')->trim()->slug()->to_string();   // "relatorio-mensal"
 *   (string) str('ItemName')->snake();                         // "item_name"
 */
class stringable implements JsonSerializable, \Stringable
{
    /** @param string $value Initial text. Prefer the str() helper. */
    public function __construct(private string $value = '')
    {
    }

    /** Slug: "Relatório Mensal" → "relatorio-mensal". */
    public function slug(string $divider = '-'): self
    {
        return new self(str::slugfy($this->value, $divider));
    }

    /** camelCase: "item name" → "itemName". */
    public function camel(): self
    {
        return new self(str::camel($this->value));
    }

    /** snake_case: "ItemName" → "item_name". */
    public function snake(string $delimiter = '_'): self
    {
        return new self(str::snake($this->value, $delimiter));
    }

    /** StudlyCase: "item_name" → "ItemName". */
    public function studly(): self
    {
        return new self(str::studly($this->value));
    }

    /** kebab-case: "ItemName" → "item-name". */
    public function kebab(): self
    {
        return new self(str::kebab($this->value));
    }

    /** Limits the character count, appending $end when it cuts. */
    public function limit(int $limit = 100, string $end = '...'): self
    {
        return new self(str::limit($this->value, $limit, $end));
    }

    /** Limits the word count, appending $end when it cuts. */
    public function words(int $words = 100, string $end = '...'): self
    {
        return new self(str::words($this->value, $words, $end));
    }

    /** Plain-text summary: strips HTML and cuts without breaking words. */
    public function excerpt(int $length = 160, string $end = '...'): self
    {
        return new self(str::excerpt($this->value, $length, $end));
    }

    /** Uppercase text. */
    public function upper(): self
    {
        return new self(mb_strtoupper($this->value));
    }

    /** Lowercase text. */
    public function lower(): self
    {
        return new self(mb_strtolower($this->value));
    }

    /** Capitalizes the first letter of each word. */
    public function title(): self
    {
        return new self(mb_convert_case($this->value, MB_CASE_TITLE, 'UTF-8'));
    }

    /** Strips the given characters from both ends. */
    public function trim(string $characters = " \n\r\t\v\0"): self
    {
        return new self(trim($this->value, $characters));
    }

    /** Replaces occurrences (like str_replace()). */
    public function replace(string|array $search, string|array $replace): self
    {
        return new self(str_replace($search, $replace, $this->value));
    }

    /** Appends text at the end. */
    public function append(string ...$values): self
    {
        return new self($this->value . implode('', $values));
    }

    /** Prepends text at the start. */
    public function prepend(string ...$values): self
    {
        return new self(implode('', $values) . $this->value);
    }

    /** Whether the text contains the snippet (an empty snippet returns false). */
    public function contains(string $needle): bool
    {
        return $needle !== '' && str_contains($this->value, $needle);
    }

    /** Whether the text starts with the snippet. */
    public function starts_with(string $needle): bool
    {
        return str_starts_with($this->value, $needle);
    }

    /** Whether the text ends with the snippet. */
    public function ends_with(string $needle): bool
    {
        return str_ends_with($this->value, $needle);
    }

    /** Character count. */
    public function length(): int
    {
        return mb_strlen($this->value);
    }

    /** Whether the text is empty. */
    public function is_empty(): bool
    {
        return $this->value === '';
    }

    /** Whether the text is not empty. */
    public function is_not_empty(): bool
    {
        return $this->value !== '';
    }

    /** The text as a string. */
    public function to_string(): string
    {
        return $this->value;
    }

    /** The text as a string. */
    public function __toString(): string
    {
        return $this->value;
    }

    /** Serializes as the text itself. */
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
