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
    /** @param string $value Texto inicial. Prefira o helper str(). */
    public function __construct(private string $value = '')
    {
    }

    /** Slug: "Espada Lendária" → "espada-lendaria". */
    public function slug(string $divider = '-'): self
    {
        return new self(str::slugfy($this->value, $divider));
    }

    /** camelCase: "nome do item" → "nomeDoItem". */
    public function camel(): self
    {
        return new self(str::camel($this->value));
    }

    /** snake_case: "NomeDoItem" → "nome_do_item". */
    public function snake(string $delimiter = '_'): self
    {
        return new self(str::snake($this->value, $delimiter));
    }

    /** StudlyCase: "nome_do_item" → "NomeDoItem". */
    public function studly(): self
    {
        return new self(str::studly($this->value));
    }

    /** kebab-case: "NomeDoItem" → "nome-do-item". */
    public function kebab(): self
    {
        return new self(str::kebab($this->value));
    }

    /** Limita a quantidade de caracteres, acrescentando $end quando corta. */
    public function limit(int $limit = 100, string $end = '...'): self
    {
        return new self(str::limit($this->value, $limit, $end));
    }

    /** Limita a quantidade de palavras, acrescentando $end quando corta. */
    public function words(int $words = 100, string $end = '...'): self
    {
        return new self(str::words($this->value, $words, $end));
    }

    /** Resumo em texto puro: remove HTML e corta sem quebrar palavras. */
    public function excerpt(int $length = 160, string $end = '...'): self
    {
        return new self(str::excerpt($this->value, $length, $end));
    }

    /** Texto em maiúsculas. */
    public function upper(): self
    {
        return new self(mb_strtoupper($this->value));
    }

    /** Texto em minúsculas. */
    public function lower(): self
    {
        return new self(mb_strtolower($this->value));
    }

    /** Primeira letra de cada palavra em maiúscula. */
    public function title(): self
    {
        return new self(mb_convert_case($this->value, MB_CASE_TITLE, 'UTF-8'));
    }

    /** Remove os caracteres informados das pontas. */
    public function trim(string $characters = " \n\r\t\v\0"): self
    {
        return new self(trim($this->value, $characters));
    }

    /** Substitui ocorrências (como str_replace()). */
    public function replace(string|array $search, string|array $replace): self
    {
        return new self(str_replace($search, $replace, $this->value));
    }

    /** Acrescenta texto ao final. */
    public function append(string ...$values): self
    {
        return new self($this->value . implode('', $values));
    }

    /** Acrescenta texto ao início. */
    public function prepend(string ...$values): self
    {
        return new self(implode('', $values) . $this->value);
    }

    /** Indica se o texto contém o trecho (trecho vazio devolve false). */
    public function contains(string $needle): bool
    {
        return $needle !== '' && str_contains($this->value, $needle);
    }

    /** Indica se o texto começa com o trecho. */
    public function starts_with(string $needle): bool
    {
        return str_starts_with($this->value, $needle);
    }

    /** Indica se o texto termina com o trecho. */
    public function ends_with(string $needle): bool
    {
        return str_ends_with($this->value, $needle);
    }

    /** Quantidade de caracteres. */
    public function length(): int
    {
        return mb_strlen($this->value);
    }

    /** Indica se o texto é vazio. */
    public function is_empty(): bool
    {
        return $this->value === '';
    }

    /** Indica se o texto não é vazio. */
    public function is_not_empty(): bool
    {
        return $this->value !== '';
    }

    /** O texto como string. */
    public function to_string(): string
    {
        return $this->value;
    }

    /** O texto como string. */
    public function __toString(): string
    {
        return $this->value;
    }

    /** Serializa como o próprio texto. */
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
