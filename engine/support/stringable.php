<?php

namespace MUCRM\engine\support;

use JsonSerializable;

/**
 * Wrapper fluente e imutável para manipulação de strings.
 *
 * Criado pelo helper str('texto'). Cada método retorna uma NOVA instância,
 * então o valor original nunca é alterado. As transformações reutilizam
 * {@see str} — não há lógica duplicada aqui.
 *
 *   str('  Espada Lendária  ')->trim()->slug()->to_string();   // "espada-lendaria"
 *   (string) str('NomeDoItem')->snake();                       // "nome_do_item"
 */
class stringable implements JsonSerializable, \Stringable
{
    public function __construct(private string $value = '')
    {
    }

    public function slug(string $divider = '-'): self
    {
        return new self(str::slugfy($this->value, $divider));
    }

    public function camel(): self
    {
        return new self(str::camel($this->value));
    }

    public function snake(string $delimiter = '_'): self
    {
        return new self(str::snake($this->value, $delimiter));
    }

    public function studly(): self
    {
        return new self(str::studly($this->value));
    }

    public function kebab(): self
    {
        return new self(str::kebab($this->value));
    }

    public function limit(int $limit = 100, string $end = '...'): self
    {
        return new self(str::limit($this->value, $limit, $end));
    }

    public function words(int $words = 100, string $end = '...'): self
    {
        return new self(str::words($this->value, $words, $end));
    }

    public function excerpt(int $length = 160, string $end = '...'): self
    {
        return new self(str::excerpt($this->value, $length, $end));
    }

    public function upper(): self
    {
        return new self(mb_strtoupper($this->value));
    }

    public function lower(): self
    {
        return new self(mb_strtolower($this->value));
    }

    public function title(): self
    {
        return new self(mb_convert_case($this->value, MB_CASE_TITLE, 'UTF-8'));
    }

    public function trim(string $characters = " \n\r\t\v\0"): self
    {
        return new self(trim($this->value, $characters));
    }

    public function replace(string|array $search, string|array $replace): self
    {
        return new self(str_replace($search, $replace, $this->value));
    }

    public function append(string ...$values): self
    {
        return new self($this->value . implode('', $values));
    }

    public function prepend(string ...$values): self
    {
        return new self(implode('', $values) . $this->value);
    }

    public function contains(string $needle): bool
    {
        return $needle !== '' && str_contains($this->value, $needle);
    }

    public function starts_with(string $needle): bool
    {
        return str_starts_with($this->value, $needle);
    }

    public function ends_with(string $needle): bool
    {
        return str_ends_with($this->value, $needle);
    }

    public function length(): int
    {
        return mb_strlen($this->value);
    }

    public function is_empty(): bool
    {
        return $this->value === '';
    }

    public function is_not_empty(): bool
    {
        return $this->value !== '';
    }

    public function to_string(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
