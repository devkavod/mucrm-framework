<?php

namespace MUCRM\engine\audit;

use MUCRM\engine\eloquent\relations\morph_many;

/**
 * Change history for a model: every create, update, delete and restore becomes a
 * row in audits, with the fields that changed (before and after), the author,
 * the real IP, the request_id and the date.
 *
 *   class customer extends model
 *   {
 *       use auditable;
 *
 *       // Optional: fields that stay out of the trail (on top of $hidden).
 *       protected array $auditExclude = ['ultimo_acesso'];
 *   }
 *
 *   $cliente->limite_credito = '7500.00';
 *   $cliente->save();       // audits: updated, {"limite_credito":"5000.00"} → {"limite_credito":"7500.00"}
 *
 *   $cliente->audits;       // the rows, oldest first
 *
 * Never stored: $hidden fields (password, tokens), the primary key and the
 * timestamps. A field with an encrypted cast shows up as '[cifrado]': the history
 * shows that it changed without keeping the value. A save() that only touches
 * updated_at writes no row.
 *
 * save_quietly() and audit::without_auditing() do not write.
 */
trait auditable
{
    /** Database values before the update in progress (kept on updating). */
    private ?array $auditBefore = null;

    /** Record values when the delete started. */
    private ?array $auditDeleting = null;

    /** true between restoring and restored: the update becomes a restored event. */
    private bool $auditRestoring = false;

    /** Writes the history on the model's events (created, updated, deleted, restored). */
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

        // soft_deletes: restore() does a save(); the row is written as restored.
        static::register_event('restoring', static function ($model): void {
            $model->audit_mark_restoring();
        });
    }

    /** This record's audit rows, in the order they happened. */
    public function audits(): morph_many
    {
        return $this->morph_many(audit::class, 'auditable')->order_by('id');
    }

    /** Writes the "created" row. */
    protected function audit_created(): void
    {
        audit::record($this, 'created', null, $this->audit_values($this->attributes));
    }

    /** Keeps the values from before the update, to compare later. */
    protected function audit_remember_original(): void
    {
        $this->auditBefore = $this->original;
    }

    /** Writes the "updated" (or "restored") row with only the fields that changed. */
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

        // Only updated_at changed (or nothing the trail shows): no row.
        if ($old === [] && $new === []) {
            return;
        }

        audit::record($this, $event, $old, $new);
    }

    /** Keeps the record's values before it is deleted. */
    protected function audit_remember_deleting(): void
    {
        $this->auditDeleting = $this->attributes;
    }

    /** Writes the "deleted" row with the values the record had. */
    protected function audit_deleted(): void
    {
        $values = $this->audit_values($this->auditDeleting ?? $this->attributes);

        $this->auditDeleting = null;

        audit::record($this, 'deleted', $values, null);
    }

    /** Marks that the next update is a restore. */
    protected function audit_mark_restoring(): void
    {
        $this->auditRestoring = true;
    }

    /**
     * Values that may go into the history. Left out: hidden and excluded fields, the primary key
     * and the timestamps. An enum becomes its value, a date becomes text, encrypted becomes '[cifrado]'.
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

    /** @return list<string> Fields from $auditExclude, when the model declares it. */
    private function audit_excluded(): array
    {
        return property_exists($this, 'auditExclude') ? array_values((array) $this->auditExclude) : [];
    }

    /**
     * The same value in different types ('5000.00' from the database and 5000.0 from
     * the form, '1' and 1) is not a change.
     */
    private static function audit_same(mixed $a, mixed $b): bool
    {
        $a = self::audit_plain($a);
        $b = self::audit_plain($b);

        if ($a === $b) {
            return true;
        }

        // Numbers: compare them as text without extra zeros ('5000.00' = '5000'). Turning
        // them into float would lose digits of a very large value.
        if (is_numeric($a) && is_numeric($b) && !is_bool($a) && !is_bool($b)) {
            return self::audit_number($a) === self::audit_number($b);
        }

        // A boolean in the model compared with the 0 or 1 that comes from the database.
        $flags = [0, 1, '0', '1'];

        if (is_bool($a) && in_array($b, $flags, true)) {
            return $a === (bool) $b;
        }

        if (is_bool($b) && in_array($a, $flags, true)) {
            return $b === (bool) $a;
        }

        return false;
    }

    /** A number as text without zeros that don't change the value: '007.50' becomes '7.5'. */
    private static function audit_number(int|float|string $value): string
    {
        $text = is_float($value) ? (string) $value : trim((string) $value);

        // A number written like 1.5E3: turn it into float to get the plain number.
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

    /** Turns the value into something that fits in the history's JSON. */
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
