<?php

namespace MUCRM\engine\audit;

use MUCRM\engine\eloquent\relations\morph_many;

/**
 * Trilha de auditoria do model: cada criação, alteração, exclusão e restauração
 * vira uma linha em audits, com os campos que mudaram (antes e depois), o autor,
 * o IP real, o request_id e a data.
 *
 *   class customer extends model
 *   {
 *       use auditable;
 *
 *       // Opcional: campos que não entram na trilha (além dos $hidden).
 *       protected array $auditExclude = ['ultimo_acesso'];
 *   }
 *
 *   $cliente->limite_credito = '7500.00';
 *   $cliente->save();       // audits: updated, {"limite_credito":"5000.00"} → {"limite_credito":"7500.00"}
 *
 *   $cliente->audits;       // as linhas, da mais antiga para a mais nova
 *
 * Nunca entram: os campos de $hidden (senha, tokens), a chave primária e os
 * timestamps. Campo com cast encrypted aparece como '[cifrado]': a trilha mostra que
 * mudou sem guardar o valor. Um save() que só muda o updated_at não gera linha.
 *
 * save_quietly() e audit::without_auditing() não gravam.
 */
trait auditable
{
    /** Valores do banco antes do update em curso (guardados no updating). */
    private ?array $auditBefore = null;

    /** Valores do registro quando o delete começou. */
    private ?array $auditDeleting = null;

    /** true entre o restoring e o restored: o update vira o evento restored. */
    private bool $auditRestoring = false;

    public static function bootauditable(): void
    {
        static::created(static function ($model): void {
            $model->audit_created();
        });

        static::updating(static function ($model): void {
            $model->audit_remember_original();
        });

        static::updated(static function ($model): void {
            $model->audit_updated();
        });

        static::deleting(static function ($model): void {
            $model->audit_remember_deleting();
        });

        static::deleted(static function ($model): void {
            $model->audit_deleted();
        });

        // soft_deletes: restore() faz um save(); a linha sai como restored.
        static::register_event('restoring', static function ($model): void {
            $model->audit_mark_restoring();
        });
    }

    /** As linhas de auditoria deste registro, na ordem em que aconteceram. */
    public function audits(): morph_many
    {
        return $this->morph_many(audit::class, 'auditable')->order_by('id');
    }

    protected function audit_created(): void
    {
        audit::record($this, 'created', null, $this->audit_values($this->attributes));
    }

    protected function audit_remember_original(): void
    {
        $this->auditBefore = $this->original;
    }

    protected function audit_updated(): void
    {
        $before = $this->auditBefore ?? [];
        $event  = $this->auditRestoring ? 'restored' : 'updated';

        $this->auditBefore    = null;
        $this->auditRestoring = false;

        $old = [];
        $new = [];

        foreach ($this->attributes as $field => $value) {
            $previous = $before[$field] ?? null;

            if (array_key_exists($field, $before) && self::audit_same($previous, $value)) {
                continue;
            }

            $old[$field] = $previous;
            $new[$field] = $value;
        }

        $old = $this->audit_values($old);
        $new = $this->audit_values($new);

        // Só o updated_at mudou (ou nada que a trilha mostra): sem linha.
        if ($old === [] && $new === []) {
            return;
        }

        audit::record($this, $event, $old, $new);
    }

    protected function audit_remember_deleting(): void
    {
        $this->auditDeleting = $this->attributes;
    }

    protected function audit_deleted(): void
    {
        $values = $this->audit_values($this->auditDeleting ?? $this->attributes);

        $this->auditDeleting = null;

        audit::record($this, 'deleted', $values, null);
    }

    protected function audit_mark_restoring(): void
    {
        $this->auditRestoring = true;
    }

    /**
     * Valores que a trilha pode guardar: sem ocultos, sem os excluídos, sem chave e
     * timestamps; enum vira o valor, data vira texto, cifrado vira '[cifrado]'.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function audit_values(array $attributes): array
    {
        $skip = array_merge(
            (array) $this->hidden,
            $this->audit_excluded(),
            [$this->get_primary_key()]
        );

        if ($this->timestamps) {
            $skip[] = $this->createdAt;
            $skip[] = $this->updatedAt;
        }

        $values = [];

        foreach ($attributes as $field => $value) {
            if (in_array($field, $skip, true)) {
                continue;
            }

            $cast = (string) ($this->casts[$field] ?? '');

            $values[$field] = str_starts_with($cast, 'encrypted') && $value !== null
                ? audit::ENCRYPTED
                : self::audit_plain($value);
        }

        return $values;
    }

    /** @return list<string> Campos de $auditExclude, quando o model declara. */
    private function audit_excluded(): array
    {
        return property_exists($this, 'auditExclude') ? array_values((array) $this->auditExclude) : [];
    }

    /**
     * O mesmo valor em tipos diferentes ('5000.00' do banco e 5000.0 do formulário,
     * '1' e 1) não é alteração.
     */
    private static function audit_same(mixed $a, mixed $b): bool
    {
        $a = self::audit_plain($a);
        $b = self::audit_plain($b);

        if ($a === $b) {
            return true;
        }

        // Número: compara o texto normalizado ('5000.00' = '5000'), sem passar por
        // float, que perderia dígitos de um valor grande.
        if (is_numeric($a) && is_numeric($b) && !is_bool($a) && !is_bool($b)) {
            return self::audit_number($a) === self::audit_number($b);
        }

        // Booleano do model contra 0/1 do banco.
        $flags = [0, 1, '0', '1'];

        if (is_bool($a) && in_array($b, $flags, true)) {
            return $a === (bool) $b;
        }

        if (is_bool($b) && in_array($a, $flags, true)) {
            return $b === (bool) $a;
        }

        return false;
    }

    /** Número em texto sem zeros que não mudam o valor: '007.50' vira '7.5'. */
    private static function audit_number(int|float|string $value): string
    {
        $text = is_float($value) ? (string) $value : trim((string) $value);

        // Notação científica (1.5E3): aí o float é o caminho.
        if (stripos($text, 'e') !== false) {
            $text = (string) (float) $text;
        }

        $negative = str_starts_with($text, '-');
        $text     = ltrim($text, '+-');

        [$integer, $fraction] = array_pad(explode('.', $text, 2), 2, '');

        $integer  = ltrim($integer, '0');
        $fraction = rtrim($fraction, '0');
        $integer  = $integer === '' ? '0' : $integer;

        $number = $fraction === '' ? $integer : $integer . '.' . $fraction;

        return $negative && $number !== '0' ? '-' . $number : $number;
    }

    /** Valor que vai para o JSON da trilha. */
    private static function audit_plain(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof \JsonSerializable) {
            return $value->jsonSerialize();
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if (is_object($value)) {
            return get_class($value);
        }

        return $value;
    }
}
