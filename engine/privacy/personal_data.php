<?php

namespace MUCRM\engine\privacy;

/**
 * Contrato LGPD de um model que guarda dados pessoais.
 *
 *   class customer extends model implements personal_data
 *   {
 *       use auditable;
 *
 *       // Os registros do titular. $subject é o que o app usa para achar a pessoa
 *       // (CPF, e-mail): o mesmo valor passado no php mucrm privacy:export.
 *       public static function of_subject(string $subject): iterable
 *       {
 *           return static::query()->where('cpf', $subject)->get();
 *       }
 *
 *       // Direito de acesso: o que vai para o arquivo do titular.
 *       public function export_personal_data(): array
 *       {
 *           return [
 *               'nome'     => $this->nome,
 *               'email'    => $this->email,
 *               'telefone' => $this->telefone,
 *           ];
 *       }
 *
 *       // Direito de eliminação: troca o que identifica a pessoa e salva.
 *       // O que a lei manda guardar (ex.: dados fiscais) fica.
 *       public function anonymize(): void
 *       {
 *           $this->nome     = 'Titular anonimizado';
 *           $this->email    = null;
 *           $this->telefone = null;
 *           $this->save();
 *       }
 *   }
 *
 * Registro que não pode ser tocado (nota fiscal dentro do prazo legal): declare no
 * model um método retention_reason(): ?string. Devolvendo um texto, a anonimização
 * pula o registro e mostra o motivo.
 *
 *   php mucrm privacy:export 123.456.789-09
 *   php mucrm privacy:anonymize 123.456.789-09 --force
 */
interface personal_data
{
    /**
     * Registros deste model que pertencem ao titular.
     *
     * @return iterable<static> A coleção da consulta (->get()) ou um array.
     */
    public static function of_subject(string $subject): iterable;

    /**
     * Dados pessoais do registro, para o arquivo do titular.
     *
     * @return array<string, mixed>
     */
    public function export_personal_data(): array;

    /** Troca os dados que identificam a pessoa (ou apaga o registro) e salva. */
    public function anonymize(): void;
}
