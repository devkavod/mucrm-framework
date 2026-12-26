<?php

namespace MUCRM\engine\privacy;

/**
 * Used by models that store personal data, to answer the requests of the LGPD
 * (the Brazilian data protection law): see my data, erase my data.
 *
 *   class customer extends model implements personal_data
 *   {
 *       use auditable;
 *
 *       // Records for this subject. $subject is whatever the app uses to find
 *       // the person (tax id, email): the same value passed to php mucrm privacy:export.
 *       public static function of_subject(string $subject): iterable
 *       {
 *           return static::query()->where('cpf', $subject)->get();
 *       }
 *
 *       // Access request: what goes into the subject's file.
 *       public function export_personal_data(): array
 *       {
 *           return [
 *               'nome'     => $this->nome,
 *               'email'    => $this->email,
 *               'telefone' => $this->telefone,
 *           ];
 *       }
 *
 *       // Erasure request: replace whatever identifies the person, then save.
 *       // Keep what the law says you must keep (tax records, for example).
 *       public function anonymize(): void
 *       {
 *           $this->nome     = 'Titular anonimizado';
 *           $this->email    = null;
 *           $this->telefone = null;
 *           $this->save();
 *       }
 *   }
 *
 * A record that must not be touched (an invoice still inside the legal retention
 * window): add retention_reason(): ?string on the model. A non-empty string skips
 * that record and shows the reason.
 *
 *   php mucrm privacy:export 123.456.789-09
 *   php mucrm privacy:anonymize 123.456.789-09 --force
 */
interface personal_data
{
    /**
     * Records of this model that belong to the subject.
     *
     * @return iterable<static> The query collection (->get()) or an array.
     */
    public static function of_subject(string $subject): iterable;

    /**
     * Personal data from this record, for the subject's file.
     *
     * @return array<string, mixed>
     */
    public function export_personal_data(): array;

    /** Replaces the data that identifies the person (or deletes the record) and saves. */
    public function anonymize(): void;
}
