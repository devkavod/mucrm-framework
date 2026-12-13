<?php

namespace MUCRM\engine\privacy;

use MUCRM\engine\audit\audit;
use MUCRM\engine\audit\auditable;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\model_finder;
use MUCRM\engine\support\clock;

/**
 * Pedidos do titular (LGPD): o arquivo com os dados dele e a anonimização.
 * Usado pelos comandos privacy:export e privacy:anonymize; o app pode chamar direto
 * (uma tela do DPO, por exemplo).
 *
 *   $dados   = privacy::export('123.456.789-09');
 *   $relato  = privacy::anonymize('123.456.789-09');
 *
 * Os models entram pelo contrato personal_data (ver o exemplo lá).
 */
final class privacy
{
    /**
     * Os dados do titular em todos os models com personal_data.
     *
     * @param list<class-string>|null $models Só estes (padrão: os do app).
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
     * Anonimiza tudo o que é do titular. Com $pretend, só diz o que faria.
     *
     * Para cada registro: retention_reason() com texto mantém o registro; senão roda
     * anonymize() sem auditar os valores pessoais, troca nas auditorias antigas os
     * valores dos campos que mudaram por '[anonimizado]' e grava uma linha
     * "anonymized" (só com os valores novos, que não identificam ninguém).
     * Tudo numa transação do banco padrão: um erro desfaz o pedido inteiro.
     *
     * @param list<class-string>|null $models
     * @return list<array{model: string, id: string, status: string, reason: string|null}>
     *         status: anonymized, kept ou pending (no $pretend).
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
     * Models do app com o contrato personal_data.
     *
     * @return list<class-string>
     */
    public static function models(): array
    {
        return model_finder::implementing(personal_data::class);
    }

    /** Nome do model no arquivo e no relatório: o apelido do morph_map ou o nome da classe. */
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

        // Sem auditar: a linha de "updated" guardaria o dado pessoal no antes.
        audit::without_auditing(static function () use ($record): void {
            $record->anonymize();
        });

        if (in_array(auditable::class, model_finder::traits_of(get_class($record)), true)) {
            self::scrub_audits($record, $before, $id);
        }

        return array_merge($line, ['status' => 'anonymized']);
    }

    /**
     * Auditorias antigas sem o dado pessoal e uma linha "anonymized".
     *
     * @param array<string, mixed> $before
     */
    private static function scrub_audits(object $record, array $before, string $id): void
    {
        // anonymize() apagou o registro: some tudo o que a trilha guardava dele.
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
     * Registros do titular no model, sem nulos.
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
     * Valor que cabe no JSON do arquivo: data vira texto, enum vira o valor.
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
