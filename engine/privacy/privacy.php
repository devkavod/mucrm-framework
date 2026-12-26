<?php

namespace MUCRM\engine\privacy;

use MUCRM\engine\audit\audit;
use MUCRM\engine\audit\auditable;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\model_finder;
use MUCRM\engine\support\clock;

/**
 * Requests that a person makes under the LGPD (the Brazilian data protection law):
 * a file with their data, and anonymization (removing what identifies the person).
 * Used by privacy:export and privacy:anonymize; the app can also call it directly
 * (from a privacy screen, for example).
 *
 *   $data   = privacy::export('123.456.789-09');
 *   $report = privacy::anonymize('123.456.789-09');
 *
 * Only models that implement personal_data take part (see the example there).
 */
final class privacy
{
    /**
     * The subject's data across every model that implements personal_data.
     *
     * @param list<class-string>|null $models Only these (default: the app's).
     * @return array{titular: string, gerado_em: string, dados: array<string, list<array<string, mixed>>>}
     */
    public static function export(string $subject, ?array $models = null): array
    {
        $data = [];

        foreach ($models ?? self::models() as $class) {
            $records = [];

            foreach (self::records_of($class, $subject) as $record) {
                $records[] = self::plain($record->export_personal_data());
            }

            if ($records !== []) {
                $data[self::label($class)] = $records;
            }
        }

        return [
            'titular'   => $subject,
            'gerado_em' => clock::format('Y-m-d H:i:s'),
            'dados'     => $data,
        ];
    }

    /**
     * Anonymizes everything that belongs to the subject. With $pretend, only reports what it would do.
     *
     * For each record: if retention_reason() returns a text, the record is kept. If not,
     * anonymize() runs without writing the personal values to the audit, the old audit
     * rows have the changed fields replaced with '[anonimizado]', and an "anonymized" row
     * is written with the new values only, which do not identify anyone.
     * Everything runs in one transaction on the default connection: if there is an error, nothing changes.
     *
     * @param list<class-string>|null $models
     * @return list<array{model: string, id: string, status: string, reason: string|null}>
     *         status: anonymized, kept, or pending (when $pretend).
     */
    public static function anonymize(string $subject, bool $pretend = false, ?array $models = null): array
    {
        $run = static function () use ($subject, $pretend, $models): array {
            $report = [];

            foreach ($models ?? self::models() as $class) {
                foreach (self::records_of($class, $subject) as $record) {
                    $report[] = self::anonymize_record($record, $pretend);
                }
            }

            return $report;
        };

        if ($pretend) {
            return $run();
        }

        return connection::get_instance()->transaction($run);
    }

    /**
     * App models that implement personal_data.
     *
     * @return list<class-string>
     */
    public static function models(): array
    {
        return model_finder::implementing(personal_data::class);
    }

    /** Model name in the file and the report: the morph_map alias, or the class name. */
    public static function label(string $class): string
    {
        $alias = array_search($class, model::morph_map(), true);

        if ($alias !== false) {
            return (string) $alias;
        }

        $parts = explode('\\', $class);

        return (string) end($parts);
    }

    /**
     * @return array{model: string, id: string, status: string, reason: string|null}
     */
    private static function anonymize_record(object $record, bool $pretend): array
    {
        $id     = (string) $record->{$record->get_primary_key()};
        $line   = ['model' => self::label(get_class($record)), 'id' => $id, 'status' => 'pending', 'reason' => null];
        $reason = method_exists($record, 'retention_reason') ? $record->retention_reason() : null;

        if (is_string($reason) && $reason !== '') {
            return array_merge($line, ['status' => 'kept', 'reason' => $reason]);
        }

        if ($pretend) {
            return $line;
        }

        $before = $record->get_attributes();

        // Without auditing: an "updated" row would store the personal data as the old values.
        audit::without_auditing(static function () use ($record): void {
            $record->anonymize();
        });

        if (in_array(auditable::class, model_finder::traits_of(get_class($record)), true)) {
            self::scrub_audits($record, $before, $id);
        }

        return array_merge($line, ['status' => 'anonymized']);
    }

    /**
     * Removes the personal data from the old audit rows and writes an "anonymized" row.
     *
     * @param array<string, mixed> $before
     */
    private static function scrub_audits(object $record, array $before, string $id): void
    {
        // anonymize() deleted the record: remove everything the audit kept about it.
        if (!$record->exists) {
            $ghost = clone $record;
            $ghost->force_fill([$record->get_primary_key() => $id]);

            audit::scrub($ghost);
            audit::record($ghost, 'anonymized', null, null);

            return;
        }

        $after   = $record->get_attributes();
        $changed = [];

        foreach ($after as $field => $value) {
            if (!array_key_exists($field, $before) || $before[$field] !== $value) {
                $changed[] = (string) $field;
            }
        }

        audit::scrub($record, $changed);

        $values = [];

        foreach ($changed as $field) {
            $values[$field] = $after[$field];
        }

        audit::record($record, 'anonymized', null, $record->audit_values($values));
    }

    /**
     * The person's records in this model, without the null ones.
     *
     * @return list<object>
     */
    private static function records_of(string $class, string $subject): array
    {
        if (!is_subclass_of($class, personal_data::class)) {
            throw new \InvalidArgumentException("{$class} não implementa personal_data.");
        }

        $records = [];

        foreach ($class::of_subject($subject) as $record) {
            if ($record instanceof personal_data) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * A value that fits in the export JSON: dates become text, enums become their value.
     */
    private static function plain(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map([self::class, 'plain'], $value);
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof \JsonSerializable) {
            return self::plain($value->jsonSerialize());
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return $value;
    }
}
